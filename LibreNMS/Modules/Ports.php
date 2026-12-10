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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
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
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\Mac;

class Ports extends LegacyModule
{
    use RequiresPollingMethod;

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
        $rows = $this->source($os)?->pollPorts($ports->values()->all(), $device->selectedPortPolling()->isEnabled()) ?? [];
        $rows = $this->associateSamples($device, $ports, $rows, $association);
        if ($rows === []) {
            return;
        }

        $samples = DB::transaction(fn () => $this->recordSamples($device, $ports, $rows, $time));
        $measurement = new PortMeasurement;
        foreach ($samples as $index => $counters) {
            $measurement->store($datastore, $device, $ports[$index], $counters, $rows[$index]);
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

    /** @param list<array{ifIndex: int, ...<string, mixed>}> $rows */
    private function syncPorts(Device $device, array $rows): void
    {
        if (! array_any($rows, fn (array $row) => implode('', PortIdentity::normalize($row)) !== '')) {
            return;
        }
        $association = $device->polling()->snmp()->portAssociationMode;
        $rows = array_column($rows, null, 'ifIndex');

        $faster = DB::transaction(function () use ($device, $rows, $association): array {
            Device::whereKey($device->device_id)->lockForUpdate()->firstOrFail(['device_id']);
            $ports = $device->ports()->orderByDesc('deleted')->orderBy('port_id')->get();
            $byIndex = $ports->keyBy('ifIndex');
            $byName = $ports->keyBy('ifName');
            $missing = $ports->where('deleted', false)->keyBy('port_id');
            $byIdentity = $association === 'ifIndex' ? null : $ports->groupBy($association)
                ->map(fn ($group) => $group->keyBy('ifIndex'));
            $filter = new PortFilter($device->os);
            $parser = new PortDescription;
            $groupId = LibrenmsConfig::get('ports.default_group');
            $group = $groupId ? PortGroup::find($groupId) : null;
            $skipUnmappable = LibrenmsConfig::getOsSetting($device->os, 'ports.exclude.unmappable', LibrenmsConfig::get('ports.exclude.unmappable', false));
            $identities = $overrides = $faster = [];
            foreach ($rows as $row) {
                $index = $row['ifIndex'];
                $identity = PortIdentity::normalize($row);
                if ($identity['ifName'] === '' && $identity['ifDescr'] === '' && $identity['ifAlias'] === '') {
                    $missing->forget($byIndex->get($index)?->port_id);
                    continue;
                }
                if (! $filter->accepts($identity + $row)) {
                    continue;
                }
                $identity = PortIdentity::withFallbacks($identity);
                $name = $identity['ifName'];
                $namedPort = $byName->get($name);
                [$alias, $override] = PortIdentity::localAlias($device, $name, $namedPort, empty($row['keepStoredAlias']) ? null : $namedPort);
                $identity['ifAlias'] = $alias ?? $identity['ifAlias'];
                $identities[$index] = $identity;
                $overrides[$index] = $override;
            }
            $seen = [];
            foreach ($identities as $index => $identity) {
                $row = $rows[$index];
                $key = $identity[$association] ?? $index;
                $port = ($byIdentity === null || $key === '') ? $byIndex->get($index)
                    : $this->matchIdentity($byIdentity->get($key), $index, $key, $identities, $association);
                if ($port && isset($seen[$port->port_id])) {
                    $port = null;
                }
                if (! $port && $key === '' && $skipUnmappable) {
                    continue;
                }
                $port ??= new Port(['device_id' => $device->device_id]);
                $port->fill($identity + ['ifIndex' => $row['ifIndex']] + $this->metadata($device, $identity['ifName'], $row));
                if ($port->exists) {
                    if ($port->ifSpeed > $port->getRawOriginal('ifSpeed')) {
                        $faster[] = $port;
                    }
                    foreach (Arr::only($port->getDirty(), ['ifSpeed', 'ifDuplex']) as $field => $value) {
                        Eventlog::log("$field: " . ($port->getRawOriginal($field) ?? 'NULL') . " -> $value", $device, 'interface', Severity::Notice, $port->port_id);
                    }
                    if ($port->deleted) {
                        $port->deleted = false;
                    }
                } else {
                    $port->fill(Arr::only($row, ['ifOperStatus', 'ifAdminStatus']));
                    $port->save(); // Custom parsers can request the assigned port ID.
                    $group?->ports()->attach($port->port_id);
                }
                $parser->apply($port, $device, $row, $overrides[$index]);
                if ($port->isDirty()) {
                    $port->save();
                }
                $seen[$port->port_id] = true;
                $missing->forget($port->port_id);
            }
            if ($missing->isNotEmpty()) {
                $device->ports()->whereIntegerInRaw('port_id', $missing->keys())->update(['deleted' => true]);
            }

            return $faster;
        });

        foreach ($faster as $port) {
            PortMeasurement::tuneSpeedLimit($device, $port);
        }
    }

    /**
     * @param  SupportCollection<int, Port>|null  $candidates
     * @param  array<int, array<string, string>>  $identities
     */
    private function matchIdentity(?SupportCollection $candidates, int $index, string $key, array $identities, string $association): ?Port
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
     * @param  array<string, mixed>  $row
     * @return array<model-property<Port>, mixed>
     */
    private function metadata(Device $device, string $ifName, array $row): array
    {
        $data = Arr::only($row, ['ifType', 'ifMtu', 'ifPhysAddress', 'ifConnectorPresent',
            'ifDuplex', 'ifTrunk', 'ifVlan', 'pagpOperationMode', 'pagpPortState', 'pagpPartnerDeviceId', 'pagpPartnerLearnMethod',
            'pagpPartnerIfIndex', 'pagpPartnerGroupIfIndex', 'pagpPartnerDeviceName', 'pagpEthcOperationMode', 'pagpDeviceId', 'pagpGroupIfIndex']);
        $speed = PortMeasurement::speed($device, $ifName, $row);
        if ($speed !== null) {
            $data['ifSpeed'] = $speed;
        }
        if (isset($row['EtherLike-MIB::dot3StatsDuplexStatus'])) {
            $data['ifDuplex'] = $row['EtherLike-MIB::dot3StatsDuplexStatus'];
        }
        if (! is_numeric($data['ifMtu'] ?? null)) {
            unset($data['ifMtu']);
        }
        if (isset($data['ifPhysAddress'])) {
            $data['ifPhysAddress'] = Mac::parseSnmp($data['ifPhysAddress'])->hex();
        }
        if (isset($data['ifConnectorPresent']) && ! in_array($data['ifConnectorPresent'], ['true', 'false'], true)) {
            $data['ifConnectorPresent'] = null;
        }

        return $data;
    }

    /**
     * @param  Collection<int, Port>  $ports
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @return array<int, array{ifIndex: int, ...<string, mixed>}>
     */
    private function associateSamples(Device $device, Collection $ports, array $rows, string $association): array
    {
        $rows = array_intersect_key(array_column($rows, null, 'ifIndex'), $ports->all());
        if ($association === 'ifIndex' || $rows === []) {
            return $rows;
        }

        $portsByName = $association === 'ifAlias' ? $ports->keyBy('ifName') : null;

        // An ifIndex can be reused between discoveries. Wait for discovery to associate the new interface.
        return array_filter($rows, function (array $row) use ($device, $ports, $portsByName, $association): bool {
            $port = $ports[$row['ifIndex']];
            $identity = PortIdentity::withFallbacks(PortIdentity::normalize($row));
            if ($portsByName !== null) {
                $keepStoredAlias = ! empty($row['keepStoredAlias']) && $port->ifName === $identity['ifName'];
                [$alias] = PortIdentity::localAlias($device, $identity['ifName'], $portsByName->get($identity['ifName']), $keepStoredAlias ? $port : null);
                $identity['ifAlias'] = $alias ?? $identity['ifAlias'];
            }

            return $identity[$association] === (string) $port->getRawOriginal($association);
        });
    }

    /**
     * @param  Collection<int, Port>  $ports
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, float|int|string|null>>
     */
    private function recordSamples(Device $device, Collection $ports, array $rows, int $time): array
    {
        $existing = $device->ports()->pluck('port_id')->flip();
        $base = $extended = $samples = [];
        foreach ($ports as $index => $port) {
            $row = $rows[$index] ?? null;
            if (! $row || ! $existing->has($port->port_id) || $port->poll_time >= $time) {
                continue;
            }
            $hasCounters = empty($row['skipCounters']) && PortMeasurement::hasCounters($row);
            PortMeasurement::updateLink($device, $port, $row);
            if (! $hasCounters) {
                continue;
            }
            [$counters, $statistics] = PortMeasurement::sample($port, $row, $time);
            $base[] = ['port_id' => $port->port_id] + $counters;
            $extended[] = ['port_id' => $port->port_id] + $statistics;
            $samples[$index] = $counters + $statistics;
        }
        foreach (['ports' => $base, 'ports_statistics' => $extended] as $table => $values) {
            foreach (array_chunk($values, 200) as $chunk) {
                DB::table($table)->upsert($chunk, ['port_id']);
            }
        }

        return $samples;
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
