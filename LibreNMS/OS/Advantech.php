<?php

namespace LibreNMS\OS;

class Advantech extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withPortAliases(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);

        return $this->portAssociationMode() === 'ifAlias' ? $this->withPortAliases($ports) : $ports;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPortAliases(array $ports): array
    {
        foreach ($this->portTable('ADVANTECH-EKI-PRONEER-MIB::description') as $index => $values) {
            if (isset($ports[$index], $values['description'])) {
                $ports[$index]['ifAlias'] = $values['description'];
            }
        }

        return $ports;
    }
}
