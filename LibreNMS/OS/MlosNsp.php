<?php

namespace LibreNMS\OS;

class MlosNsp extends Generic
{
    protected function discoverPortRows(): array
    {
        $indexes = $this->getDevice()->ports()->orderByDesc('deleted')->orderBy('port_id')->pluck('ifIndex', 'ifName')->all();

        return $this->withTrellixPorts(parent::discoverPortRows(), 'TRELLIX-SENSOR-CONF-MIB::intfPortTable', $indexes, true);
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withTrellixPorts(parent::pollPortRows($knownPorts, $selected), ['TRELLIX-SENSOR-CONF-MIB::intfPortTable', 'TRELLIX-SENSOR-PERF-MIB::intfPortIf64Table'], array_column($knownPorts, 'ifIndex', 'ifName'));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  string|list<string>  $oids
     * @param  array<array-key, int>  $indexes
     * @return array<array-key, array<string, mixed>>
     */
    private function withTrellixPorts(array $ports, string|array $oids, array $indexes, bool $discover = false): array
    {
        $rows = $this->portTable($oids);
        $speeds = [1 => 10000000, 100000000, 1000000000, 10000000000, 40000000000];
        // IF-MIB and the vendor table use different indexes. Join on the interface name.
        $interfaces = [];
        foreach ($ports as $index => $port) {
            foreach (['ifName', 'ifDescr'] as $field) {
                if (! empty($port[$field])) {
                    $interfaces[$port[$field]] = $index;
                }
            }
        }
        $nextIndex = max([-1, ...array_keys($ports), ...array_values($indexes)]) + 1;
        foreach ($rows as $row) {
            if (! isset($row['intfPortIfDescr'])) {
                continue;
            }
            $name = $row['intfPortIfDescr'];
            $index = $interfaces[$name] ?? $indexes[$name] ?? null;
            if ($index === null || (isset($ports[$index]) && ! isset($interfaces[$name]))) {
                if (! $discover) {
                    continue;
                }
                $index = $nextIndex++;
            }
            $ports[$index] = ($ports[$index] ?? []) + $this->mapPortFields($row, [
                'ifInOctets' => 'intfPortTotalBytesRecv64',
                'ifOutOctets' => 'intfPortTotalBytesSent64',
                'ifInUcastPkts' => 'intfPortTotalUnicastPktsRecv64',
                'ifOutUcastPkts' => 'intfPortTotalUnicastPktsSent64',
                'ifInErrors' => 'intfPortTotalCRCErrorsRecv64',
                'ifOutErrors' => 'intfPortTotalCRCErrorsSent64',
            ]) + [
                'ifDescr' => $row['intfPortIfDescr'],
                'ifName' => $row['intfPortIfDescr'],
                'ifType' => 'ethernetCsmacd',
                'ifSpeed' => $speeds[$row['intfPortSpeed'] ?? 0] ?? null,
                'ifDuplex' => ($row['intfPortEnableFullDuplex'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifOperStatus' => ($row['intfPortIfOperStatus'] ?? 0) == 1 ? 'up' : 'down',
                'ifAdminStatus' => ($row['intfPortIfAdminStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return $ports;
    }
}
