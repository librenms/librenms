<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Cnmatrix extends Generic
{
    protected function modifyPortData(array $rows): array
    {
        foreach (array_intersect_key(SnmpQuery::walk('ARICENT-CFA-MIB::ifMainDesc')->throwIfFailed()->pluck(), $rows) as $index => $alias) {
            $rows[$index]['ifAlias'] = $alias;
        }

        return $rows;
    }
}
