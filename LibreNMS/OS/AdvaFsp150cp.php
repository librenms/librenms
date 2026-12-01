<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class AdvaFsp150cp extends Generic
{
    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        $oids = ['FSP150-MIB::fsp150IfConfigUserString', 'ENTITY-MIB::entPhysicalName'];
        $rows = SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => $values) {
            if (isset($ports[$index])) {
                $ports[$index] = PortRows::mapFields($values, ['ifAlias' => 'FSP150-MIB::fsp150IfConfigUserString', 'ifName' => 'ENTITY-MIB::entPhysicalName']) + $ports[$index];
            }
        }

        return array_values($ports);
    }
}
