<?php

namespace LibreNMS\OS;

class Ecosdn extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        $aliases = \SnmpQuery::numeric()->walk('.1.3.6.1.4.1.45555.3.2.1.10')->throwIfConnectionError()->values();
        foreach ($rows as $index => &$row) {
            $alias = $aliases[".1.3.6.1.4.1.45555.3.2.1.10.$index"] ?? null;
            if ($alias === null) {
                unset($row['ifAlias']); // Keep the stored alias.
            } else {
                $row['ifAlias'] = $alias;
            }
        }

        return $rows;
    }
}
