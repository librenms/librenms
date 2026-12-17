<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class AdvaFsp150cp extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        $oids = ['FSP150-MIB::fsp150IfConfigUserString', 'ENTITY-MIB::entPhysicalName'];
        $values = SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex();
        foreach (array_intersect_key($values, $rows) as $index => $vendor) {
            $rows[$index] = IfMibRow::map($vendor, ['ifAlias' => 'FSP150-MIB::fsp150IfConfigUserString', 'ifName' => 'ENTITY-MIB::entPhysicalName']) + $rows[$index];
        }

        return $rows;
    }
}
