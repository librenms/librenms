<?php

namespace LibreNMS\OS;

use SnmpQuery;

class AdvaFsp150cp extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withPhysicalPortNames(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withPhysicalPortNames(parent::pollPortRows($knownPorts, $selected));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPhysicalPortNames(array $ports): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        $oids = ['FSP150-MIB::fsp150IfConfigUserString', 'ENTITY-MIB::entPhysicalName'];
        $rows = SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex();
        foreach ($rows as $index => $values) {
            if (isset($ports[$index])) {
                $ports[$index] = $this->mapPortFields($values, ['ifAlias' => 'FSP150-MIB::fsp150IfConfigUserString', 'ifName' => 'ENTITY-MIB::entPhysicalName']) + $ports[$index];
            }
        }

        return array_values($ports);
    }
}
