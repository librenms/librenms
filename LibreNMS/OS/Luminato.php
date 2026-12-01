<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Luminato extends Generic
{
    public function pollPorts(array $ports, bool $selected): array
    {
        $rows = parent::pollPorts($ports, $selected);
        if ($rows === []) {
            return [];
        }

        $connectors = SnmpQuery::enumStrings()->walk('IF-MIB::ifConnectorPresent')->throwIfFailed()->valuesByIndex();
        foreach ($rows as &$row) {
            $connector = $connectors[$row['ifIndex']]['IF-MIB::ifConnectorPresent'] ?? null;
            if ($connector !== null) {
                $row['ifConnectorPresent'] = $connector;
            }
        }

        return $this->transformPortRows($rows);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    protected function transformPortRows(array $ports): array
    {
        foreach ($ports as &$port) {
            if (empty($port['ifOperStatus']) && isset($port['ifConnectorPresent'])) {
                $port['ifOperStatus'] = $port['ifConnectorPresent'] === 'true' ? 'up' : 'down';
            }
            if (isset($port['ifSpeed'])) {
                if ((int) $this->getDevice()->version >= 20) {
                    $port['ifHighSpeed'] = $port['ifSpeed'];
                } else {
                    unset($port['ifHighSpeed']);
                }
            }
        }

        return $ports;
    }
}
