<?php

namespace LibreNMS\Ports;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\PortGroup;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Mac;

final readonly class PortInventory
{
    /** @param array<array-key, array<string, mixed>> $rows Raw discovery rows keyed by SNMP index. */
    public function __construct(public array $rows, public bool $complete = true, private string $association = 'ifIndex')
    {
    }

    public function sync(Device $device): void
    {
        if ($this->rows === []) {
            return;
        }
        DB::transaction(function () use ($device): void {
            Device::whereKey($device->device_id)->lockForUpdate()->firstOrFail(['device_id']);
            $ports = $device->ports()->orderByDesc('deleted')->orderBy('port_id')->get();
            $byIndex = $ports->keyBy('ifIndex');
            $byName = $ports->keyBy('ifName');
            $missing = $ports->where('deleted', false)->keyBy('port_id');
            $byIdentity = $this->association === 'ifIndex' ? null : $ports->groupBy($this->association)
                ->map(fn ($group) => $group->keyBy('ifIndex'));
            $filter = new PortFilter($device->os);
            $parser = new PortDescription;
            $groupId = LibrenmsConfig::get('default_port_group');
            $group = $groupId ? PortGroup::find($groupId) : null;
            $identities = $overrides = [];
            foreach ($this->rows as $index => $row) {
                if (! ctype_digit((string) $index)) {
                    continue;
                }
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
                [$alias, $override] = PortIdentity::localAlias($device, $name, $byName, empty($row['keepStoredAlias']) ? null : $byName->get($name));
                $identity['ifAlias'] = $alias ?? $identity['ifAlias'];
                $identities[$index] = $identity;
                $overrides[$index] = $override;
            }
            $seen = [];
            foreach ($identities as $index => $identity) {
                $row = $this->rows[$index];
                $name = $identity['ifName'];
                $data = $identity + ['ifIndex' => $index] + $this->metadata($row);
                $key = $data[$this->association];
                $port = ($byIdentity === null || $key === '') ? $byIndex->get($index)
                    : $this->matchIdentity($byIdentity->get($key), $index, $key, $identities);
                if ($port && isset($seen[$port->port_id])) {
                    $port = null;
                }
                if (! $port && $key === '' && LibrenmsConfig::get('ignore_unmapable_port')) {
                    continue;
                }
                $port ??= new Port(['device_id' => $device->device_id]);
                $speed = $row['ifSpeed'] ?? null;
                if (is_numeric($row['ifHighSpeed'] ?? null) && ($row['ifHighSpeed'] > 0 || ! $speed)) {
                    $speed = (int) $row['ifHighSpeed'] * 1000000;
                }
                $speed = $device->getAttrib("ifSpeed:$name", $speed);
                if (is_numeric($speed)) {
                    $data['ifSpeed'] = $speed;
                }

                $port->fill($data);
                if ($port->isDirty('ifSpeed') && $port->ifSpeed_prev === null) {
                    $port->ifSpeed_prev = $port->getRawOriginal('ifSpeed') ?? 0;
                }
                if ($port->exists) {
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
            if ($this->complete && $missing->isNotEmpty()) {
                $device->ports()->whereIntegerInRaw('port_id', $missing->keys())->update(['deleted' => true]);
            }
        });
    }

    /**
     * @param  Collection<int, Port>|null  $candidates
     * @param  array<int, array<string, string>>  $identities
     */
    private function matchIdentity(?Collection $candidates, int $index, string $key, array $identities): ?Port
    {
        if ($candidates === null || $candidates->has($index) || $candidates->count() !== 1) {
            return $candidates?->get($index);
        }

        // The index moved. Reserve the original port if another row still reports its identity there.
        $port = $candidates->first();

        return ($identities[$port->ifIndex][$this->association] ?? null) === $key ? null : $port;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<model-property<Port>, mixed>
     */
    private function metadata(array $row): array
    {
        $data = array_intersect_key($row, array_flip(['ifType', 'ifMtu', 'ifPhysAddress', 'ifConnectorPresent',
            'ifDuplex', 'ifTrunk', 'ifVlan', 'pagpOperationMode', 'pagpPortState', 'pagpPartnerDeviceId', 'pagpPartnerLearnMethod',
            'pagpPartnerIfIndex', 'pagpPartnerGroupIfIndex', 'pagpPartnerDeviceName', 'pagpEthcOperationMode', 'pagpDeviceId', 'pagpGroupIfIndex']));
        if (isset($row['dot3StatsDuplexStatus'])) {
            $data['ifDuplex'] = $row['dot3StatsDuplexStatus'];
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
}
