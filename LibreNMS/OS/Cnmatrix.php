<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Cnmatrix extends Generic
{
    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        $rows = SnmpQuery::walk('ARICENT-CFA-MIB::ifMainDesc')->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            $alias = $rows[$port['ifIndex']]['ARICENT-CFA-MIB::ifMainDesc'] ?? null;
            if ($alias !== null) {
                $port['ifAlias'] = $alias;
            }
        }

        return $ports;
    }
}
