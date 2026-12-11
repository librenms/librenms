<?php

/**
 * Ports.php
 *
 * Interface discovery and polling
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
 * @copyright  2023 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Modules;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\PortGroup;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\PortDataSource;
use LibreNMS\OS;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Ports\PortDescription;
use LibreNMS\Ports\PortFilter;
use LibreNMS\Ports\PortIdentity;
use LibreNMS\Ports\PortMeasurement;
use LibreNMS\Ports\PortSample;
use LibreNMS\Traits\RequiresPollingMethod;

class Ports extends LegacyModule
{
    use RequiresPollingMethod;
    use SyncsModels;

    public function __construct()
    {
        parent::__construct('ports');
    }

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    public function pollingMethods(Device $device): array
    {
        if (! $this->useNewModule()) {
            return [PollingMethodType::Snmp];
        }

        return [PollingMethodType::Snmp, ...app(PollingMethodRegistry::class)->providing(PortDataSource::class)];
    }

    public function discover(OS $os): void
    {
        if (! $this->useNewModule()) {
            parent::discover($os);

            return;
        }

        $source = $this->source($os);
        if ($source !== null) {
            $this->syncPorts($os->getDevice(), $source->discoverPorts());
        }
    }

    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        if (! $this->useNewModule()) {
            parent::poll($os, $datastore);

            return;
        }

        $device = $os->getDevice();
        $ports = $device->ports()->isValid()->with('statistics')->get()->keyBy('ifIndex');
        if ($ports->isEmpty()) {
            return;
        }

        $time = now()->timestamp;
        $association = $device->polling()->snmp()->portAssociationMode;
        $samples = $this->source($os)?->pollPorts($ports, $device->selectedPortPolling()->isEnabled()) ?? [];
        $samples = $this->associateSamples($device, $ports, $samples, $association);
        if ($samples === []) {
            return;
        }

        $recorded = DB::transaction(fn () => $this->recordSamples($device, $ports, $samples, $time));
        $measurement = new PortMeasurement;
        foreach ($recorded as $index => $counters) {
            $measurement->store($datastore, $device, $ports[$index], $counters, $samples[$index]->drops);
        }
    }

    public function dataExists(Device $device): bool
    {
        return $device->ports()->isNotDeleted()->exists();
    }

    public function cleanup(Device $device): int
    {
        return $device->ports()->isNotDeleted()->update(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    public function dump(Device $device, string $type): array
    {
        $ports = $device->ports()->toBase()
            ->leftJoin('ports_statistics', 'ports_statistics.port_id', '=', 'ports.port_id')
            ->orderBy('ports.ifIndex')->orderBy('ports.ifDescr')->orderBy('ports.ifName')
            ->get()
            ->map(fn ($row) => Arr::except((array) $row, ['device_id', 'port_id', 'poll_time', 'poll_period', 'ifVrf']));

        return $ports->isEmpty() ? [] : ['ports' => $ports->all()];
    }

    /** @param Collection<array-key, Port> $discovered */
    private function syncPorts(Device $device, Collection $discovered): void
    {
        $discovered = $discovered->keyBy('ifIndex');
        $reported = $discovered->map(PortIdentity::reported(...));
        if ($reported->every(PortIdentity::isEmpty(...))) {
            return;
        }
        $association = $device->polling()->snmp()->portAssociationMode;

        $faster = DB::transaction(function () use ($device, $discovered, $reported, $association): array {
            Device::whereKey($device->device_id)->lockForUpdate()->firstOrFail(['device_id']);
            $existing = $device->ports()->orderByDesc('deleted')->orderBy('port_id')->get();
            $byIndex = $existing->keyBy('ifIndex');
            $byName = $existing->keyBy('ifName');
            $missing = $existing->where('deleted', false)->keyBy('port_id');
            $byIdentity = $association === 'ifIndex' ? null : $existing->groupBy($association)
                ->map(fn ($group) => $group->keyBy('ifIndex'));
            $filter = new PortFilter($device->os);
            $skipUnmappable = LibrenmsConfig::getOsSetting($device->os, 'ports.exclude.unmappable', LibrenmsConfig::get('ports.exclude.unmappable', false));
            $identities = [];
            foreach ($discovered as $index => $port) {
                if (PortIdentity::isEmpty($reported[$index])) {
                    $missing->forget($byIndex->get($index)?->port_id);
                    continue;
                }
                if ($filter->accepts($reported[$index] + $port->getAttributes())) {
                    $identities[$index] = PortIdentity::resolve($device, $reported[$index], $byName);
                }
            }

            $models = new Collection;
            $claimed = [];
            foreach ($identities as $index => $identity) {
                $key = $identity[$association] ?? $index;
                $match = ($byIdentity === null || $key === '') ? $byIndex->get($index)
                    : $this->matchIdentity($byIdentity->get($key), $index, $key, $identities, $association);
                if ($match && isset($claimed[$match->port_id])) {
                    $match = null;
                }
                if (! $match && $key === '' && $skipUnmappable) {
                    continue;
                }
                $port = $discovered[$index]->fill($identity);
                $speed = PortMeasurement::speed($device, $identity['ifName'], $port->ifSpeed);
                if ($speed !== null) {
                    $port->ifSpeed = $speed;
                }
                if ($match) {
                    // Polling owns the link status of known ports.
                    unset($port->ifOperStatus, $port->ifAdminStatus);
                    // deleted is a 0/1 column; ints keep it out of the dirty check when unchanged.
                    $port->fill(['port_id' => $match->port_id, 'deleted' => 0]);
                    $claimed[$match->port_id] = true;
                    $missing->forget($match->port_id);
                }
                $models->push($port);
            }
            foreach ($missing as $port) {
                $models->push(new Port(['port_id' => $port->port_id, 'deleted' => 1]));
            }

            // Every stored port given to the sync has a model, so none is deleted.
            $synced = $this->syncModels($device, 'ports', $models, $existing->whereIn('port_id', $models->pluck('port_id')));

            return $this->afterSync($device, $synced);
        });

        foreach ($faster as $port) {
            PortMeasurement::tuneSpeedLimit($device, $port);
        }
    }

    /**
     * Log link changes, describe the ports and add new ones to the default group.
     *
     * @param  Collection<array-key, Port>  $ports
     * @return list<Port> The ports that became faster
     */
    private function afterSync(Device $device, Collection $ports): array
    {
        $groupId = LibrenmsConfig::get('ports.default_group');
        $group = $groupId ? PortGroup::find($groupId) : null;
        $parser = new PortDescription;
        $faster = [];
        foreach ($ports as $port) {
            if ($port->deleted) {
                continue;
            }
            if ($port->wasRecentlyCreated) {
                $group?->ports()->attach($port->port_id);
            } else {
                $previous = $port->getPrevious();
                foreach (['ifSpeed', 'ifDuplex'] as $field) {
                    if ($port->wasChanged($field)) {
                        Eventlog::log("$field: " . ($previous[$field] ?? 'NULL') . ' -> ' . $port->getRawOriginal($field), $device, 'interface', Severity::Notice, $port->port_id);
                    }
                }
                if ($port->wasChanged('ifSpeed') && $port->ifSpeed > ($previous['ifSpeed'] ?? 0)) {
                    $faster[] = $port;
                }
            }
            // Custom parsers can read the assigned port ID.
            $parser->apply($port, $device);
            $port->save();
        }

        return $faster;
    }

    /**
     * @param  Collection<int, Port>|null  $candidates
     * @param  array<int, array<string, string>>  $identities
     */
    private function matchIdentity(?Collection $candidates, int $index, string $key, array $identities, string $association): ?Port
    {
        if ($candidates === null || $candidates->has($index)) {
            return $candidates?->get($index);
        }

        if ($candidates->count() > 1) {
            $candidates = $candidates->where('deleted', false);
        }
        if ($candidates->count() !== 1) {
            return null;
        }

        // The index moved. Reserve the original port if another row still reports its identity there.
        $port = $candidates->first();

        return ($identities[$port->ifIndex][$association] ?? null) === $key ? null : $port;
    }

    /**
     * @param  EloquentCollection<int, Port>  $ports
     * @param  array<int, PortSample>  $samples
     * @return array<int, PortSample>
     */
    private function associateSamples(Device $device, EloquentCollection $ports, array $samples, string $association): array
    {
        $samples = array_intersect_key($samples, $ports->all());
        if ($association === 'ifIndex' || $samples === []) {
            return $samples;
        }

        $portsByName = $ports->keyBy('ifName');

        // An ifIndex can be reused between discoveries. Wait for discovery to associate the new interface.
        return array_filter($samples, function (PortSample $sample, int $index) use ($device, $ports, $portsByName, $association): bool {
            $identity = PortIdentity::resolve($device, PortIdentity::reported($sample), $portsByName);

            return $identity[$association] === (string) $ports[$index]->getRawOriginal($association);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  EloquentCollection<int, Port>  $ports
     * @param  array<int, PortSample>  $samples
     * @return array<int, array<string, float|int|string|null>>
     */
    private function recordSamples(Device $device, EloquentCollection $ports, array $samples, int $time): array
    {
        $existing = $device->ports()->pluck('port_id')->flip();
        $base = $extended = $recorded = [];
        foreach ($ports as $index => $port) {
            $sample = $samples[$index] ?? null;
            if (! $sample || ! $existing->has($port->port_id) || $port->poll_time >= $time) {
                continue;
            }
            PortMeasurement::updateLink($device, $port, $sample);
            $counters = $sample->counters();
            if ($counters === []) {
                continue;
            }
            [$main, $statistics] = PortMeasurement::sample($port, $counters, $time);
            $base[] = ['port_id' => $port->port_id] + $main;
            $extended[] = ['port_id' => $port->port_id] + $statistics;
            $recorded[$index] = $main + $statistics;
        }
        foreach (['ports' => $base, 'ports_statistics' => $extended] as $table => $values) {
            foreach (array_chunk($values, 200) as $chunk) {
                DB::table($table)->upsert($chunk, ['port_id']);
            }
        }

        return $recorded;
    }

    private function useNewModule(): bool
    {
        return (int) LibrenmsConfig::get('ports.version') === 2;
    }

    private function source(OS $os): ?PortDataSource
    {
        $device = $os->getDevice();
        // Use the same configured method for inventory and counters, even when its probe fails.
        foreach ($this->pollingMethods($device) as $method) {
            if ($device->polling()->isEnabled($method)) {
                return $os->dataSource($method, PortDataSource::class);
            }
        }

        return null;
    }
}
