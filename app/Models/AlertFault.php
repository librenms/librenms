<?php

/**
 * app/Models/AlertFault.php
 *
 * Model for access to alert_faults table data. A fault is a per-entity incident
 * created when an alert rule matches; its state changes are recorded in alert_log.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace App\Models;

use App\Casts\CompressedJson;
use App\Models\Traits\AlertFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use LibreNMS\Enum\AlertState;

/**
 * @property int $id
 * @property int $rule_id
 * @property int $device_id
 * @property string|null $entity_type
 * @property int|null $entity_id
 * @property string $entity_key
 * @property int $state
 * @property int $alerted
 * @property int $open
 * @property string|null $severity
 * @property string|null $note
 * @property array<string, mixed> $info
 * @property array<string, mixed> $details
 */
class AlertFault extends DeviceRelatedModel
{
    use AlertFilters;

    public $timestamps = false;
    protected $table = 'alert_faults';
    protected $fillable = [
        'rule_id',
        'device_id',
        'entity_type',
        'entity_id',
        'entity_key',
        'state',
        'alerted',
        'open',
        'severity',
        'note',
        'info',
        'details',
        'first_seen',
        'last_seen',
        'timestamp',
    ];

    protected $casts = [
        'info' => 'array',
        'details' => CompressedJson::class,
        'first_seen' => 'datetime',
        'last_seen' => 'datetime',
        'timestamp' => 'datetime',
    ];

    /** @var list<string> */
    protected array $filterable = [
        'search',
        'state',
        'rule_id',
        'rule.severity',
        'device_id',
        'device.location_id',
        'device.groups.id',
        'unreachable',
        'scheduled_maintenance',
        'note',
    ];

    /**
     * @return array<array{key: string, label: string, type: string, endpoint?: string, options?: array<string, string>, search?: bool}>
     */
    public static function filterFieldDefinitions(?int $deviceId = null): array
    {
        return [
            ...self::alertFilterFields('ajax.select.alert-rule', $deviceId),
            [
                'key' => 'unreachable',
                'label' => __('Unreachable'),
                'type' => 'boolean',
            ],
            [
                'key' => 'scheduled_maintenance',
                'label' => __('Scheduled Maintenance'),
                'type' => 'boolean',
            ],
            [
                'key' => 'note',
                'label' => __('Notes'),
                'type' => 'text',
            ],
        ];
    }

    /**
     * @return array<string, array{int, string}>
     */
    protected static function filterStates(): array
    {
        return [
            'alerted' => [AlertState::ACTIVE, __('Alerted')],
            'acknowledged' => [AlertState::ACKNOWLEDGED, __('Acknowledged')],
            'worse' => [AlertState::WORSE, __('Worse')],
            'better' => [AlertState::BETTER, __('Better')],
            'changed' => [AlertState::CHANGED, __('Changed')],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function filterUnreachable(Builder $query, mixed $value, array $config): void
    {
        $this->scopeUnreachable($query, (bool) $value xor ($config['not'] ?? false));
    }

    public function filterScheduledMaintenance(Builder $query, mixed $value, array $config): void
    {
        $this->scopeScheduledMaintenance($query, (bool) $value xor ($config['not'] ?? false));
    }

    // ---- Query scopes ----

    /**
     * Faults on devices whose parents are all down (the device is unreachable rather than failed).
     *
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    public function scopeUnreachable($query, bool $unreachable = true): Builder
    {
        $hasParent = fn ($q) => $q
            ->from('device_relationships')
            ->whereColumn('device_relationships.child_device_id', 'alert_faults.device_id');

        $hasUpParent = fn ($q) => $q
            ->from('device_relationships')
            ->join('devices as parent_devices', 'parent_devices.device_id', '=', 'device_relationships.parent_device_id')
            ->whereColumn('device_relationships.child_device_id', 'alert_faults.device_id')
            ->where('parent_devices.status', '!=', 0);

        return $unreachable
            ? $query->whereExists($hasParent)->whereNotExists($hasUpParent)
            : $query->where(fn ($q) => $q->whereNotExists($hasParent)->orWhereExists($hasUpParent));
    }

    /**
     * Faults on devices inside an active scheduled maintenance (alert schedule).
     * A schedule covers the device itself, or every device of a scheduled location or device group.
     *
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    public function scopeScheduledMaintenance($query, bool $inMaintenance = true): Builder
    {
        // how the devices of each schedulable type are found, keyed by the class alert_schedulables refers to
        $targets = [
            Device::class => fn ($q) => $q->whereColumn('alert_schedulables.alert_schedulable_id', 'alert_faults.device_id'),
            Location::class => fn ($q) => $q
                ->join('devices as scheduled_devices', 'scheduled_devices.location_id', '=', 'alert_schedulables.alert_schedulable_id')
                ->whereColumn('scheduled_devices.device_id', 'alert_faults.device_id'),
            DeviceGroup::class => fn ($q) => $q
                ->join('device_group_device', 'device_group_device.device_group_id', '=', 'alert_schedulables.alert_schedulable_id')
                ->whereColumn('device_group_device.device_id', 'alert_faults.device_id'),
        ];

        $scheduled = function ($query) use ($targets): void {
            foreach ($targets as $class => $devices) {
                // alert_schedulables stores the morph alias, older rows can still hold the class name
                $types = array_unique([Relation::getMorphAlias($class), $class]);

                $query->orWhereExists(fn ($q) => $devices(
                    $q->from('alert_schedulables')
                        ->whereIn('alert_schedulables.alert_schedulable_type', $types)
                        ->whereIn('alert_schedulables.schedule_id', AlertSchedule::isActive()->select('schedule_id'))
                ));
            }
        };

        return $inMaintenance ? $query->where($scheduled) : $query->whereNot($scheduled);
    }

    /**
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    public function scopeOpen($query): Builder
    {
        return $query->where('alert_faults.open', 1);
    }

    /**
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    protected function scopeOnEnabledDevicesAndRules(Builder $query): Builder
    {
        return $query->whereHas('device', fn (Builder $device) => $device->where('disabled', 0))
            ->whereHas('rule', fn (Builder $rule) => $rule->enabled());
    }

    /**
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    public function scopeActive($query): Builder
    {
        return $query->where('state', AlertState::ACTIVE);
    }

    /**
     * @param  Builder<AlertFault>  $query
     * @return Builder<AlertFault>
     */
    public function scopeAcknowledged($query): Builder
    {
        return $query->where('state', AlertState::ACKNOWLEDGED);
    }

    // ---- Define Relationships ----

    /**
     * @return BelongsTo<AlertRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'rule_id', 'id');
    }

    /**
     * @return HasMany<AlertLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(AlertLog::class, 'fault_id');
    }

    /**
     * The entity this fault is about (Port, Sensor, Device, ...), resolved via the morph map.
     *
     * @return MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function entity(): MorphTo
    {
        return $this->morphTo('entity', 'entity_type', 'entity_id');
    }
}
