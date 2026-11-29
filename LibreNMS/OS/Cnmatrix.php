<?php

namespace LibreNMS\OS;

class Cnmatrix extends Generic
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
        foreach ($this->portTable('ARICENT-CFA-MIB::ifMainDesc') as $index => $values) {
            if (isset($ports[$index], $values['ifMainDesc'])) {
                $ports[$index]['ifAlias'] = $values['ifMainDesc'];
            }
        }

        return $ports;
    }
}
