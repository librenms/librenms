<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class Wavence extends Generic
{
    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $map = ['ifHCInOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRCO', 'ifHCOutOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTTO',
            'ifInErrors' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRSEF', 'ifInDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTDF', 'ifOutDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTDF'];
        $counters = SnmpQuery::walk(array_values($map))->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            if (($port['ifType'] ?? '') === 'ethernetCsmacd') {
                $port = PortRows::mapFields($counters[$port['ifIndex']] ?? [], $map) + $port;
            }
        }

        return $ports;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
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
