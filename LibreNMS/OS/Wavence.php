<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class Wavence extends Generic
{
    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $map = ['ifHCInOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRCO', 'ifHCOutOctets' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTTO',
            'ifInErrors' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTRSEF', 'ifInDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintRxTDF', 'ifOutDiscards' => 'OPTICSIM-ETHPM-MIB::ethAggrMaintTxTDF'];
        $counters = SnmpQuery::walk(array_values($map))->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            if ($ports->get($index)?->ifType === 'ethernetCsmacd') {
                $row = IfMibRow::map($counters[$index] ?? [], $map) + $row;
            }
        }

        return $rows;
    }

    protected function transformPortRows(array $rows): array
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
