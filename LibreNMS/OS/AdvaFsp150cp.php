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

        return $this->portAssociationMode() !== 'ifIndex' ? $this->withPhysicalPortNames($ports) : $ports;
    }

    private function withPhysicalPortNames(array $ports): array
    {
        foreach ($this->portTable(['FSP150-MIB::fsp150IfConfigUserString', 'ENTITY-MIB::entPhysicalName']) as $index => $values) {
            if (isset($ports[$index])) {
                $ports[$index] = $this->mapPortFields($values, ['ifAlias' => 'fsp150IfConfigUserString', 'ifName' => 'entPhysicalName']) + $ports[$index];
            }
        }

        return $ports;
    }
}
