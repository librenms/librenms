<?php

namespace LibreNMS\OS;

class AdvaFsp150cp extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withPhysicalPortNames(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);
        $association = $this->portAssociationMode();

        return $association === 'ifIndex' ? $ports : $this->withPhysicalPortNames($ports, includeAlias: $association === 'ifAlias');
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPhysicalPortNames(array $ports, bool $includeAlias = true): array
    {
        $oids = $includeAlias ? ['FSP150-MIB::fsp150IfConfigUserString'] : [];
        $oids[] = 'ENTITY-MIB::entPhysicalName';
        foreach ($this->portTable($oids) as $index => $values) {
            if (isset($ports[$index])) {
                $ports[$index] = $this->mapPortFields($values, ['ifAlias' => 'fsp150IfConfigUserString', 'ifName' => 'entPhysicalName']) + $ports[$index];
            }
        }

        return $ports;
    }
}
