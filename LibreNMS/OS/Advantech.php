<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Advantech extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        foreach (array_intersect_key(SnmpQuery::walk('ADVANTECH-EKI-PRONEER-MIB::description')->throwIfFailed()->pluck(), $rows) as $index => $alias) {
            $rows[$index]['ifAlias'] = $alias;
        }

        return $rows;
    }
}
