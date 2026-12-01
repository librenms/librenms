<?php

namespace LibreNMS\OS;

use SnmpQuery;

class Advantech extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withPortAliases(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withPortAliases(parent::pollPortRows($knownPorts, $selected));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPortAliases(array $ports): array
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
