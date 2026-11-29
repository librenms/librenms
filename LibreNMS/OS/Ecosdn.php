<?php

namespace LibreNMS\OS;

class Ecosdn extends Generic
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
        $aliases = \SnmpQuery::numeric()->walk('.1.3.6.1.4.1.45555.3.2.1.10')->throwIfConnectionError()->values();
        foreach ($ports as $index => &$port) {
            $oid = ".1.3.6.1.4.1.45555.3.2.1.10.$index";
            if (isset($aliases[$oid])) {
                $port['ifAlias'] = $aliases[$oid];
            } else {
                $port['keepStoredAlias'] = true;
            }
        }

        return $ports;
    }
}
