<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Cmm extends Generic
{
    // The controller reports zero for HC counters while its 32-bit counters advance.
    protected function portMetricColumns(): array
    {
        return array_filter(parent::portMetricColumns(), fn ($field) => ! str_starts_with($field, 'ifHC'));
    }

    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $rows = SnmpQuery::walk(['CMM3-MIB::portNumber', 'CMM3-MIB::cmmPortTable'])->throwIfFailed()->valuesByIndex();

        return $this->withSwitchPorts($ports, $rows);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $rows = SnmpQuery::walk(['CMM3-MIB::cmmSwitchTable', 'CMM3-MIB::cmmPortTable'])->throwIfFailed()->valuesByIndex();

        return $this->samplesForKnownPorts($this->withSwitchPorts($ports, $rows), $knownPorts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<array-key, array<string, mixed>>
     */
    private function withSwitchPorts(array $ports, array $rows): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        foreach (array_values($rows) as $index => $row) {
            if (! isset($row['CMM3-MIB::portNumber'])) {
                continue;
            }
            $name = 'CMM Port ' . $row['CMM3-MIB::portNumber'];
            $ports[$index] = ($ports[$index] ?? []) + $this->mapPortFields($row, [
                'ifInOctets' => 'CMM3-MIB::rxOctets',
                'ifOutOctets' => 'CMM3-MIB::txOctets',
                'ifInUcastPkts' => 'CMM3-MIB::rxUnicastPkts',
                'ifOutUcastPkts' => 'CMM3-MIB::txUnicastPkts',
                'ifInErrors' => 'CMM3-MIB::rxDropPkts',
                'ifOutErrors' => 'CMM3-MIB::txDropPkts',
                'ifInBroadcastPkts' => 'CMM3-MIB::rxBroadcastPkts',
                'ifOutBroadcastPkts' => 'CMM3-MIB::txBroadcastPkts',
                'ifInMulticastPkts' => 'CMM3-MIB::rxMulticastPkts',
                'ifOutMulticastPkts' => 'CMM3-MIB::txMulticastPkts',
            ]) + [
                'ifIndex' => $index,
                'ifDescr' => $name,
                'ifName' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifDuplex' => ($row['CMM3-MIB::duplexStatus'] ?? 0) == 1 ? 'fullDuplex' : 'halfDuplex',
                'ifSpeed' => ($row['CMM3-MIB::linkSpeed'] ?? 0) == 1 ? 100000000 : 10000000,
                'ifOperStatus' => ($row['CMM3-MIB::linkStatus'] ?? 0) == 1 ? 'up' : 'down',
            ];
        }

        return array_values($ports);
    }
}
