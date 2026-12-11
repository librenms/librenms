<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class MlosNsp extends Generic
{
    protected function discoverPortRows(): array
    {
        $indexes = $this->getDevice()->ports()->orderByDesc('deleted')->orderBy('port_id')->pluck('ifIndex', 'ifName')->all();
        $rows = parent::discoverPortRows();
        $trellix = SnmpQuery::walk('TRELLIX-SENSOR-CONF-MIB::intfPortTable')->throwIfFailed()->valuesByIndex();

        return $this->withTrellixPorts($rows, $trellix, $indexes, discover: true);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $trellix = SnmpQuery::walk(['TRELLIX-SENSOR-CONF-MIB::intfPortTable', 'TRELLIX-SENSOR-PERF-MIB::intfPortIf64Table'])->throwIfFailed()->valuesByIndex();

        return $this->withTrellixPorts($rows, $trellix, $ports->pluck('ifIndex', 'ifName')->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<array-key, array<string, mixed>>  $trellix
     * @param  array<array-key, int>  $indexes
     * @return array<int, array<string, mixed>>
     */
    private function withTrellixPorts(array $rows, array $trellix, array $indexes, bool $discover = false): array
    {
        $speeds = [1 => 10000000, 100000000, 1000000000, 10000000000, 40000000000];
        // IF-MIB and the vendor table use different indexes. Join on the interface name.
        $interfaces = [];
        foreach (['ifDescr', 'ifName'] as $field) { // ifName last, so an exact name match wins
            foreach ($rows as $index => $row) {
                if (! empty($row[$field])) {
                    $interfaces[$row[$field]] = $index;
                }
            }
        }
        $nextIndex = max([-1, ...array_keys($rows), ...array_values($indexes)]) + 1;
        foreach ($trellix as $values) {
            if (! isset($values['TRELLIX-SENSOR-CONF-MIB::intfPortIfDescr'])) {
                continue;
            }
            $name = $values['TRELLIX-SENSOR-CONF-MIB::intfPortIfDescr'];
            $index = $interfaces[$name] ?? null;
            // Reuse a stored index only if no other interface occupies it.
            if ($index === null && isset($indexes[$name]) && ! isset($rows[$indexes[$name]])) {
                $index = $indexes[$name];
            }
            if ($index === null) {
                if (! $discover) {
                    continue;
                }
                $index = $nextIndex++;
            }
            $rows[$index] = ($rows[$index] ?? []) + IfMibRow::map($values, [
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
                'ifSpeed' => $speeds[$values['TRELLIX-SENSOR-CONF-MIB::intfPortSpeed'] ?? 0] ?? null,
                'ifDuplex' => ($values['TRELLIX-SENSOR-CONF-MIB::intfPortEnableFullDuplex'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifOperStatus' => ($values['TRELLIX-SENSOR-CONF-MIB::intfPortIfOperStatus'] ?? 0) == 1 ? 'up' : 'down',
                'ifAdminStatus' => ($values['TRELLIX-SENSOR-CONF-MIB::intfPortIfAdminStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return $rows;
    }
}
