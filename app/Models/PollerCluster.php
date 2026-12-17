<?php

/**
 * PollerCluster.php
 *
 * -Description-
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
 *
 * @copyright  2020 Thomas Berberich
 * @author     Thomas Berberich <sourcehhdoctor@gmail.com>
 */

namespace App\Models;

use App\Queue\WorkerNode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\InvalidNameException;

class PollerCluster extends Model
{
    use HasFactory;

    public $timestamps = false;
    protected $table = 'poller_cluster';
    protected $primaryKey = 'id';
    protected $fillable = ['poller_name'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_report' => 'datetime',
            'poller_details' => 'array',
        ];
    }

    // ---- Accessors/Mutators ----

    /**
     * @param  array|string  $groups
     */
    public function setPollerGroupsAttribute($groups): void
    {
        $this->attributes['poller_groups'] = is_array($groups) ? implode(',', $groups) : $groups;
    }

    // ---- Scopes ----

    protected function scopeIsActive(Builder $query): Builder
    {
        $default = (int) (\App\Facades\LibrenmsConfig::get('service_poller_frequency') ?? \App\Facades\LibrenmsConfig::get('rrd.step'));

        return $query->where('last_report', '>=', \DB::raw("DATE_SUB(NOW(),INTERVAL COALESCE(`poller_frequency`, $default) SECOND)"));
    }

    /**
     * Queue worker nodes, otherwise dispatcher service nodes
     */
    protected function scopeIsQueueWorker(Builder $query, bool $worker = true): Builder
    {
        return $worker
            ? $query->where('poller_version', WorkerNode::VERSION)
            : $query->where(fn (Builder $query) => $query->where('poller_version', '!=', WorkerNode::VERSION)->orWhereNull('poller_version'));
    }

    protected function scopeIsInactive(Builder $query): Builder
    {
        $default = (int) (\App\Facades\LibrenmsConfig::get('service_poller_frequency') ?? \App\Facades\LibrenmsConfig::get('rrd.step'));

        return $query->where('last_report', '<', \DB::raw("DATE_SUB(NOW(),INTERVAL COALESCE(`poller_frequency`, $default) SECOND)"));
    }

    // ---- Helpers ----

    /**
     * Stats with the primary 'poller' job ordered first.
     *
     * @return Collection<int, PollerClusterStat>
     */
    public function orderedStats(): Collection
    {
        return $this->stats->sortBy(fn (PollerClusterStat $stat): int => $stat->poller_type === 'poller' ? 0 : 1)->values();
    }

    /**
     * @return list<int>
     */
    public function groupIds(): array
    {
        $raw = $this->poller_groups === null || $this->poller_groups === ''
            ? (string) \App\Facades\LibrenmsConfig::get('distributed_poller_group', '0')
            : (string) $this->poller_groups;

        $ids = array_values(array_unique(array_map(
            intval(...),
            array_filter(explode(',', $raw), fn (string $v): bool => trim($v) !== '')
        )));

        return $ids !== [] ? $ids : [0];
    }

    /**
     * Get the value of a setting (falls back to the global value if not set on this node)
     *
     * @return mixed
     *
     * @throws InvalidNameException
     */
    public function getSettingValue(string $name)
    {
        $definition = $this->configDefinition(false);

        foreach ($definition as $entry) {
            if ($entry['name'] == $name) {
                return $entry['value'];
            }
        }

        throw new InvalidNameException("Poller group setting named \"$name\" is invalid");
    }

    /**
     * Get the frontend config definition for this poller
     *
     * @param  Collection<int, mixed>|bool|null  $groups  optionally supply full list of poller groups to avoid fetching multiple times
     * @return array[]
     */
    public function configDefinition($groups = null): array
    {
        if ($groups === null || $groups === true) {
            $groups = PollerGroup::list();
        }

        if ($this->poller_version == WorkerNode::VERSION) {
            return $this->workerConfigDefinition($groups);
        }

        $scheduleType = \App\Facades\LibrenmsConfig::get('schedule_type');

        $pollerGloballyEnabled = $scheduleType['poller'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_poller_enabled', true) : $scheduleType['poller'] == 'dispatcher';
        $discoveryGloballyEnabled = $scheduleType['discovery'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_discovery_enabled', true) : $scheduleType['discovery'] == 'dispatcher';
        $servicesGloballyEnabled = $scheduleType['services'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_services_enabled', true) : $scheduleType['services'] == 'dispatcher';
        $alertGloballyEnabled = $scheduleType['alerting'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_alerting_enabled', true) : $scheduleType['alerting'] == 'dispatcher';
        $billingGloballyEnabled = $scheduleType['billing'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_billing_enabled', true) : $scheduleType['billing'] == 'dispatcher';
        $pingGloballyEnabled = $scheduleType['ping'] == 'legacy' ? \App\Facades\LibrenmsConfig::get('service_ping_enabled', true) : $scheduleType['ping'] == 'dispatcher';

        return [
            [
                'name' => 'poller_groups',
                'default' => (string) \App\Facades\LibrenmsConfig::get('distributed_poller_group'),
                'value' => (string) ($this->poller_groups ?? \App\Facades\LibrenmsConfig::get('distributed_poller_group')),
                'type' => 'multiple',
                'options' => $groups,
            ],
            [
                'name' => 'poller_enabled',
                'default' => $pollerGloballyEnabled,
                'value' => (bool) ($this->poller_enabled ?? $pollerGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'poller_workers',
                'default' => \App\Facades\LibrenmsConfig::get('service_poller_workers'),
                'value' => $this->poller_workers ?? \App\Facades\LibrenmsConfig::get('service_poller_workers'),
                'type' => 'integer',
                'units' => 'workers',
            ],
            [
                'name' => 'poller_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_poller_frequency') ?? \App\Facades\LibrenmsConfig::get('rrd.step'),
                'value' => $this->poller_frequency ?? \App\Facades\LibrenmsConfig::get('service_poller_frequency') ?? \App\Facades\LibrenmsConfig::get('rrd.step'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'poller_down_retry',
                'default' => \App\Facades\LibrenmsConfig::get('service_poller_down_retry'),
                'value' => $this->poller_down_retry ?? \App\Facades\LibrenmsConfig::get('service_poller_down_retry'),
                'type' => 'integer',
                'units' => 'seconds',
            ],
            [
                'name' => 'discovery_enabled',
                'default' => $discoveryGloballyEnabled,
                'value' => (bool) ($this->discovery_enabled ?? $discoveryGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'discovery_workers',
                'default' => \App\Facades\LibrenmsConfig::get('service_discovery_workers'),
                'value' => $this->discovery_workers ?? \App\Facades\LibrenmsConfig::get('service_discovery_workers'),
                'type' => 'integer',
                'units' => 'workers',
            ],
            [
                'name' => 'discovery_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_discovery_frequency'),
                'value' => $this->discovery_frequency ?? \App\Facades\LibrenmsConfig::get('service_discovery_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'services_enabled',
                'default' => $servicesGloballyEnabled,
                'value' => (bool) ($this->services_enabled ?? $servicesGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'services_workers',
                'default' => \App\Facades\LibrenmsConfig::get('service_services_workers'),
                'value' => $this->services_workers ?? \App\Facades\LibrenmsConfig::get('service_services_workers'),
                'type' => 'integer',
                'units' => 'workers',
            ],
            [
                'name' => 'services_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_services_frequency'),
                'value' => $this->services_frequency ?? \App\Facades\LibrenmsConfig::get('service_services_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'billing_enabled',
                'default' => $billingGloballyEnabled,
                'value' => (bool) ($this->billing_enabled ?? $billingGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'billing_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_billing_frequency'),
                'value' => $this->billing_frequency ?? \App\Facades\LibrenmsConfig::get('service_billing_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'billing_calculate_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_billing_calculate_frequency'),
                'value' => $this->billing_calculate_frequency ?? \App\Facades\LibrenmsConfig::get('service_billing_calculate_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'alerting_enabled',
                'default' => $alertGloballyEnabled,
                'value' => (bool) ($this->alerting_enabled ?? $alertGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'alerting_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_alerting_frequency'),
                'value' => $this->alerting_frequency ?? \App\Facades\LibrenmsConfig::get('service_alerting_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'ping_enabled',
                'default' => $pingGloballyEnabled,
                'value' => (bool) ($this->ping_enabled ?? $pingGloballyEnabled),
                'type' => 'boolean',
            ],
            [
                'name' => 'ping_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_ping_frequency'),
                'value' => $this->ping_frequency ?? \App\Facades\LibrenmsConfig::get('service_ping_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'update_enabled',
                'default' => \App\Facades\LibrenmsConfig::get('service_update_enabled'),
                'value' => (bool) ($this->update_enabled ?? \App\Facades\LibrenmsConfig::get('service_update_enabled')),
                'type' => 'boolean',
                'advanced' => true,
            ],
            [
                'name' => 'update_frequency',
                'default' => \App\Facades\LibrenmsConfig::get('service_update_frequency'),
                'value' => $this->update_frequency ?? \App\Facades\LibrenmsConfig::get('service_update_frequency'),
                'type' => 'integer',
                'units' => 'seconds',
                'advanced' => true,
            ],
            [
                'name' => 'loglevel',
                'default' => \App\Facades\LibrenmsConfig::get('service_loglevel'),
                'value' => $this->loglevel ?? \App\Facades\LibrenmsConfig::get('service_loglevel'),
                'type' => 'select',
                'options' => [
                    'DEBUG' => 'DEBUG',
                    'INFO' => 'INFO',
                    'WARNING' => 'WARNING',
                    'ERROR' => 'ERROR',
                    'CRITICAL' => 'CRITICAL',
                ],
            ],
            [
                'name' => 'watchdog_enabled',
                'default' => \App\Facades\LibrenmsConfig::get('service_watchdog_enabled'),
                'value' => (bool) ($this->watchdog_enabled ?? \App\Facades\LibrenmsConfig::get('service_watchdog_enabled')),
                'type' => 'boolean',
            ],
            [
                'name' => 'watchdog_log',
                'default' => \App\Facades\LibrenmsConfig::get('log_file'),
                'value' => $this->watchdog_log ?? \App\Facades\LibrenmsConfig::get('log_file'),
                'type' => 'text',
                'advanced' => true,
            ],
        ];
    }

    /**
     * Queue worker nodes only work queues, polling work is dispatched for all nodes from the global settings
     *
     * @param  Collection<int, mixed>|false  $groups
     * @return array<int, array<string, mixed>>
     */
    private function workerConfigDefinition($groups): array
    {
        $globalGroups = (string) \App\Facades\LibrenmsConfig::get('distributed_poller_group');

        return [
            [
                'name' => 'poller_groups',
                'default' => $globalGroups,
                'value' => $this->poller_groups === null || $this->poller_groups === '' ? $globalGroups : (string) $this->poller_groups,
                'type' => 'multiple',
                'options' => $groups,
            ],
            [
                'name' => 'poller_enabled',
                'default' => true,
                'value' => (bool) ($this->poller_enabled ?? true),
                'type' => 'boolean',
            ],
            [
                'name' => 'poller_workers',
                'default' => \App\Facades\LibrenmsConfig::get('service_poller_workers'),
                'value' => $this->poller_workers ?? \App\Facades\LibrenmsConfig::get('service_poller_workers'),
                'type' => 'integer',
                'units' => 'workers',
            ],
            [
                'name' => 'discovery_enabled',
                'default' => true,
                'value' => (bool) ($this->discovery_enabled ?? true),
                'type' => 'boolean',
            ],
            [
                'name' => 'discovery_workers',
                'default' => \App\Facades\LibrenmsConfig::get('service_discovery_workers'),
                'value' => $this->discovery_workers ?? \App\Facades\LibrenmsConfig::get('service_discovery_workers'),
                'type' => 'integer',
                'units' => 'workers',
            ],
        ];
    }

    // ---- Relationships ----
    /**
     * @return HasMany<PollerClusterStat, $this>
     */
    public function stats(): HasMany
    {
        return $this->hasMany(PollerClusterStat::class, 'parent_poller', 'id');
    }
}
