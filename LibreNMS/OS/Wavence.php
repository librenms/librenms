<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Wavence extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withoutNullPortNames(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = $this->withoutNullPortNames(parent::pollPortRows($knownPorts, $selected));
        $map = ['ifHCInOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRCO', 'ifHCOutOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTTO',
            'ifInErrors' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRSEF', 'ifInDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTDF', 'ifOutDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTDF'];
        $counters = SnmpQuery::walk(array_values($map))->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            if (($port['ifType'] ?? '') === 'ethernetCsmacd') {
                $port = $this->mapPortFields($counters[$port['ifIndex']] ?? [], $map) + $port;
            }
        }

        return $ports;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withoutNullPortNames(array $ports): array
    {
        foreach ($ports as &$port) {
            foreach (['ifName', 'ifAlias'] as $field) {
                if (($port[$field] ?? '') === 'NULL') {
                    unset($port[$field]);
                }
            }
        }

        return $ports;
    }
}
