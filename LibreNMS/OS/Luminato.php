<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Luminato extends Generic
{
    protected function transformPortRows(array $rows): array
    {
        $connectors = SnmpQuery::enumStrings()->walk('IF-MIB::ifConnectorPresent')->throwIfFailed()->pluck();
        foreach ($rows as $index => &$row) {
            if (empty($row['ifOperStatus']) && isset($connectors[$index])) {
                $row['ifOperStatus'] = $connectors[$index] === 'true' ? 'up' : 'down';
            }
            if (isset($row['ifSpeed'])) {
                if ((int) $this->getDevice()->version >= 20) {
                    $row['ifHighSpeed'] = $row['ifSpeed'];
                } else {
                    unset($row['ifHighSpeed']);
                }
            }
        }

        return $rows;
    }
}
