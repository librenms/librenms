<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class MlosNsp extends Generic
{
    public function discoverPorts(): array
    {
        $indexes = $this->getDevice()->ports()->orderByDesc('deleted')->orderBy('port_id')->pluck('ifIndex', 'ifName')->all();

        $ports = parent::discoverPorts();
        $rows = SnmpQuery::walk('TRELLIX-SENSOR-CONF-MIB::intfPortTable')->throwIfFailed()->valuesByIndex();

        return $this->withTrellixPorts($ports, $rows, $indexes, discover: true);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $samples = $this->withTrellixPorts(
            parent::pollPorts($knownPorts, $selected),
            SnmpQuery::walk(['TRELLIX-SENSOR-CONF-MIB::intfPortTable', 'TRELLIX-SENSOR-PERF-MIB::intfPortIf64Table'])->throwIfFailed()->valuesByIndex(),
            array_column($knownPorts, 'ifIndex', 'ifName'),
        );

        return PortRows::forKnownPorts($samples, $knownPorts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @param  array<array-key, int>  $indexes
     * @return array<array-key, array<string, mixed>>
     */
    private function withTrellixPorts(array $ports, array $rows, array $indexes, bool $discover = false): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        $speeds = [1 => 10000000, 100000000, 1000000000, 10000000000, 40000000000];
        // IF-MIB and the vendor table use different indexes. Join on the interface name.
        $interfaces = [];
        foreach (['ifDescr', 'ifName'] as $field) { // ifName last, so an exact name match wins
            foreach ($ports as $index => $port) {
                if (! empty($port[$field])) {
                    $interfaces[$port[$field]] = $index;
                }
            }
        }
        $nextIndex = max([-1, ...array_keys($ports), ...array_values($indexes)]) + 1;
        foreach ($rows as $row) {
            if (! isset($row['TRELLIX-SENSOR-CONF-MIB::intfPortIfDescr'])) {
                continue;
            }
            $name = $row['TRELLIX-SENSOR-CONF-MIB::intfPortIfDescr'];
            $index = $interfaces[$name] ?? null;
            // Reuse a stored index only if no other interface occupies it.
            if ($index === null && isset($indexes[$name]) && ! isset($ports[$indexes[$name]])) {
                $index = $indexes[$name];
            }
            if ($index === null) {
                if (! $discover) {
                    continue;
                }
                $index = $nextIndex++;
            }
            $ports[$index] = ($ports[$index] ?? ['ifIndex' => $index]) + PortRows::mapFields($row, [
                'ifInOctets' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalBytesRecv64',
                'ifOutOctets' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalBytesSent64',
                'ifInUcastPkts' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalUnicastPktsRecv64',
                'ifOutUcastPkts' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalUnicastPktsSent64',
                'ifInErrors' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalCRCErrorsRecv64',
                'ifOutErrors' => 'TRELLIX-SENSOR-PERF-MIB::intfPortTotalCRCErrorsSent64',
            ]) + [
                'ifDescr' => $name,
                'ifName' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifSpeed' => $speeds[$row['TRELLIX-SENSOR-CONF-MIB::intfPortSpeed'] ?? 0] ?? null,
                'ifDuplex' => ($row['TRELLIX-SENSOR-CONF-MIB::intfPortEnableFullDuplex'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifOperStatus' => ($row['TRELLIX-SENSOR-CONF-MIB::intfPortIfOperStatus'] ?? 0) == 1 ? 'up' : 'down',
                'ifAdminStatus' => ($row['TRELLIX-SENSOR-CONF-MIB::intfPortIfAdminStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return array_values($ports);
    }
}
