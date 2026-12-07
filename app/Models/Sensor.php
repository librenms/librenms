<?php

namespace App\Models;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Observers\SensorObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LibreNMS\Enum\SensorCategory;
use LibreNMS\Enum\SensorState;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Models\HasSyncProtectedAttributes;
use LibreNMS\Interfaces\Models\HasSyncState;
use LibreNMS\Interfaces\Models\Keyable;
use LibreNMS\Util\Number;
use LibreNMS\Util\Rewrite;
use LibreNMS\Util\Time;

#[ObservedBy([SensorObserver::class])]
class Sensor extends SensorModel implements HasSyncProtectedAttributes, HasSyncState, Keyable
{
    use HasFactory;

    public $timestamps = false;
    protected $primaryKey = 'sensor_id';
    protected $fillable = [
        'poller_type',
        'sensor_class',
        'device_id',
        'sensor_oid',
        'sensor_index',
        'sensor_type',
        'sensor_source',
        'sensor_descr',
        'sensor_divisor',
        'sensor_current',
        'sensor_multiplier',
        'sensor_limit',
        'sensor_limit_warn',
        'sensor_limit_low',
        'sensor_limit_low_warn',
        'sensor_current',
        'entPhysicalIndex',
        'entPhysicalIndex_measured',
        'user_func',
        'group',
        'category',
        'rrd_type',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // 'sensor_class' => SensorType::class, // TODO
            'category' => SensorCategory::class,
        ];
    }

    // ---- Helper Methods ----

    public function classDescr(): string
    {
        return __('sensors.' . $this->sensor_class . '.short');
    }

    public function classDescrLong(): string
    {
        return __('sensors.' . $this->sensor_class . '.long');
    }

    /**
     * @param  bool  $userPreference  convert to the user's preferred unit, otherwise return the stored unit
     */
    public function unit(bool $userPreference = true): string
    {
        if ($userPreference && $this->sensor_class == 'temperature') {
            /** @var ?User $user */
            $user = auth()->user();

            return $user && UserPref::getPref($user, 'temp_units') == 'f' ? '°F' : '°C';
        }

        return __('sensors.' . $this->sensor_class . '.unit');
    }

    public function unitLong(): string
    {
        return __('sensors.' . $this->sensor_class . '.unit_long');
    }

    public function getGraphType(): string
    {
        return 'sensor_' . $this->sensor_class;
    }

    /**
     * Format current value for user display including units.
     */
    public function formatValue($field = 'sensor_current'): string
    {
        $value = $this->$field;

        if ($value === null) {
            return $field == 'sensor_current' ? 'NaN' : '-';
        }

        if ($field == 'sensor_current' && in_array($this->rrd_type, ['COUNTER', 'DERIVE', 'DCOUNTER', 'DDERIVE'])) {
            //compute and display an approx rate for this sensor, limits are configured as values and shown as is
            $value = Number::formatSi(max(0, $value - $this->sensor_prev) / LibrenmsConfig::get('rrd.step', 300), 2, 3, '');
        }

        /** @var ?User $user */
        $user = auth()->user();

        return match ($this->sensor_class) {
            'temperature' => $user && UserPref::getPref($user, 'temp_units') == 'f' ? Rewrite::celsiusToFahrenheit($value) . ' °F' : round($value, 2) . ' °C',
            'state' => $this->currentTranslation()->state_descr ?? 'Unknown',
            'current', 'power', 'frequency' => Number::formatSi($value, 3, 0, $this->unit()),
            'runtime' => Time::formatInterval($value * 60),
            'power_consumed' => trim(Number::formatSi($value * 1000, 5, 5, 'Wh')),
            'dbm' => round($value, 3) . ' ' . $this->unit(),
            default => $value . ' ' . $this->unit(),
        };
    }

    public function currentTranslation(): ?StateTranslation
    {
        if ($this->sensor_class !== 'state') {
            return null;
        }

        return $this->translations->firstWhere('state_value', $this->sensor_current);
    }

    /**
     * Set the state translations of a discovered state sensor.
     * They are saved for the state name of the sensor (sensor_type) when the sensor is synced.
     *
     * @param  iterable<StateTranslation|array{value: int|string, generic: int|string, descr: string, graph?: int|string}>  $states
     */
    public function withStates(iterable $states): static
    {
        $translations = new \Illuminate\Database\Eloquent\Collection;
        foreach ($states as $state) {
            $translations->push($state instanceof StateTranslation ? $state : new StateTranslation([
                'state_descr' => $state['descr'],
                'state_value' => $state['value'],
                'state_generic_value' => $state['generic'],
            ]));
        }

        return $this->setRelation('translations', $translations);
    }

    // ---- Define Relationships ----
    /**
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany<\App\Models\Eventlog, $this>
     */
    public function events(): MorphMany
    {
        return $this->morphMany(Eventlog::class, 'events', 'type', 'reference');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOneThrough<\App\Models\StateIndex, \App\Models\SensorToStateIndex, $this>
     */
    public function stateIndex(): HasOneThrough
    {
        return $this->hasOneThrough(StateIndex::class, SensorToStateIndex::class, 'sensor_id', 'state_index_id', 'sensor_id', 'state_index_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\App\Models\StateTranslation, $this>
     */
    public function translations(): BelongsToMany
    {
        return $this->belongsToMany(StateTranslation::class, 'sensors_to_state_indexes', 'sensor_id', 'state_index_id', 'sensor_id', 'state_index_id');
    }

    /**
     * Limits the device reports as unavailable
     *
     * @var string[]
     */
    private array $unavailableLimits = [];

    /**
     * Mark limits the device reports as unavailable, for example a threshold that reads -100001.
     * They stay empty: they are not guessed and discovery clears an old value.
     */
    public function withoutLimits(string ...$columns): static
    {
        foreach (array_intersect($columns, self::LIMITS) as $column) {
            $this->$column = null;
            $this->unavailableLimits[] = $column;
        }

        return $this;
    }

    public function isLimitUnavailable(string $column): bool
    {
        return in_array($column, $this->unavailableLimits, true);
    }

    public function setSyncState(Model $discovered): void
    {
        $this->unavailableLimits = $discovered instanceof self ? $discovered->unavailableLimits : [];
    }

    /**
     * Custom limits set by a user are not overwritten by discovery
     *
     * @return string[]
     */
    public function getSyncProtectedAttributes(): array
    {
        return $this->sensor_custom === 'Yes' ? self::LIMITS : [];
    }

    public function getCompositeKey(): string
    {
        return "$this->poller_type-$this->sensor_class-$this->device_id-$this->sensor_type-$this->sensor_index";
    }

    public function syncGroup(): string
    {
        return "$this->sensor_class-$this->poller_type";
    }

    /**
     * @param  Builder  $query
     * @param  SensorState  $state
     * @return Builder
     */
    public function scopeStateEq($query, $state)
    {
        return $query->whereHas('translations', function ($q) use ($state): void {
            $q->where('state_generic_value', $state)
                ->whereColumn('sensor_current', '=', 'state_value');
        });
    }

    /**
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeStateUnknown($query)
    {
        return $query->whereHas('translations', function ($q): void {
            $q->whereColumn('sensor_current', '=', 'state_value')
                ->where(function ($q): void {
                    $q->where('state_generic_value', '<', SensorState::Ok)
                        ->orWhere('state_generic_value', '>', SensorState::Error);
                });
        });
    }

    /**
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeIsCritical($query)
    {
        return $query->whereColumn('sensor_current', '<', 'sensor_limit_low')
            ->orWhereColumn('sensor_current', '>', 'sensor_limit');
    }

    /**
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeIsWarning($query)
    {
        return $query->whereColumn('sensor_current', '<', 'sensor_limit_low_warn')
            ->orWhereColumn('sensor_current', '>', 'sensor_limit_warn');
    }

    /**
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeIsDisabled($query)
    {
        return $query->where('sensor_alert', 0);
    }

    /**
     * Identity used when storing and reading a measurement of this sensor.
     * Sensors without a stable index, such as ipmi sensors, are told apart by their description.
     */
    public function metricIdentity(string $measurement): MetricIdentity
    {
        $tags = [
            'hostname' => (string) $this->device?->hostname,
            'class' => $this->sensor_class,
            'type' => $this->sensor_type,
        ];

        if ($this->poller_type == 'ipmi') {
            // the index of an ipmi sensor is only its position in the sdr
            return new MetricIdentity($measurement, $tags + ['descr' => $this->sensor_descr]);
        }

        if (LibrenmsConfig::getOsSetting($this->device?->os, 'sensor_descr')) {
            return new MetricIdentity($measurement, $tags + ['descr' => $this->sensor_descr], ['index' => $this->sensor_index]);
        }

        return new MetricIdentity($measurement, $tags + ['index' => $this->sensor_index], ['descr' => $this->sensor_descr]);
    }

    public function labels(): array
    {
        if ($this->poller_type == 'ipmi') {
            return [
                'class' => $this->sensor_class,
                'type' => $this->sensor_type,
                'descr' => $this->sensor_descr,
            ];
        }

        return [
            'class' => $this->sensor_class,
            'type' => $this->sensor_type,
            'index' => $this->sensor_index,
        ];
    }

    public function icon(): string
    {
        return SensorType::tryFrom($this->sensor_class)->icon() ?? '';
    }

    public function __toString(): string
    {
        $data = $this->only([
            'sensor_oid',
            'sensor_index',
            'sensor_type',
            'sensor_descr',
            'poller_type',
            'sensor_divisor',
            'sensor_multiplier',
            'entPhysicalIndex',
            'sensor_current',
        ]);
        $data[] = "(limits: LL: $this->sensor_limit_low, LW: $this->sensor_limit_low_warn, W: $this->sensor_limit_warn, H: $this->sensor_limit)";
        $data[] = "rrd_type = $this->rrd_type";

        return implode(', ', $data);
    }
}
