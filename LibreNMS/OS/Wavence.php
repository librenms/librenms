<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class Wavence extends Generic
{
    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);
        $map = ['ifHCInOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRCO', 'ifHCOutOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTTO',
            'ifInErrors' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRSEF', 'ifInDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTDF', 'ifOutDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTDF'];
        $counters = SnmpQuery::walk(array_values($map))->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            if ($ports->get($index)?->ifType === 'ethernetCsmacd') {
                $row = IfMibParser::map($counters[$index] ?? [], $map) + $row;
            }
        }

        return $rows;
    }

    protected function modifyPortData(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach (['ifName', 'ifAlias'] as $field) {
                if (($row[$field] ?? '') === 'NULL') {
                    unset($row[$field]);
                }
            }
        }

        return $rows;
    }
}
