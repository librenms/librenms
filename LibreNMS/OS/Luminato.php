<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use SnmpQuery;

class Luminato extends Generic
{
    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        if ($rows === []) {
            return [];
        }

        $connectors = SnmpQuery::enumStrings()->walk('IF-MIB::ifConnectorPresent')->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => &$row) {
            $connector = $connectors[$index]['IF-MIB::ifConnectorPresent'] ?? null;
            if ($connector !== null) {
                $row['ifConnectorPresent'] = $connector;
            }
        }

        return $rows;
    }

    protected function transformPortRows(array $rows): array
    {
        foreach ($rows as &$row) {
            if (empty($row['ifOperStatus']) && isset($row['ifConnectorPresent'])) {
                $row['ifOperStatus'] = $row['ifConnectorPresent'] === 'true' ? 'up' : 'down';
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
