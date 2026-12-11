<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Cnmatrix extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        $aliases = SnmpQuery::walk('ARICENT-CFA-MIB::ifMainDesc')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            $alias = $aliases[$index]['ARICENT-CFA-MIB::ifMainDesc'] ?? null;
            if ($alias !== null) {
                $row['ifAlias'] = $alias;
            }
        }

        return $rows;
    }
}
