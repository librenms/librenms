<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Advantech extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        $aliases = SnmpQuery::walk('ADVANTECH-EKI-PRONEER-MIB::description')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            $alias = $aliases[$index]['ADVANTECH-EKI-PRONEER-MIB::description'] ?? null;
            if ($alias !== null) {
                $row['ifAlias'] = $alias;
            }
        }

        return $rows;
    }
}
