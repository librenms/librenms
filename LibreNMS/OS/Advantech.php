<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Advantech extends Generic
{
    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        $rows = SnmpQuery::walk('ADVANTECH-EKI-PRONEER-MIB::description')->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            $alias = $rows[$port['ifIndex']]['ADVANTECH-EKI-PRONEER-MIB::description'] ?? null;
            if ($alias !== null) {
                $port['ifAlias'] = $alias;
            }
        }

        return $ports;
    }
}
