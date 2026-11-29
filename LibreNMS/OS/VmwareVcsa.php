<?php

namespace LibreNMS\OS;

class VmwareVcsa extends Shared\Unix
{
    protected function discoverPortRows(): array
    {
        return $this->withPortNames(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);

        return $this->portAssociationMode() !== 'ifIndex' ? $this->withPortNames($ports) : $ports;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPortNames(array $ports): array
    {
        foreach ($ports as &$port) {
            if (preg_match('/Device ([a-z0-9]+) at /', $port['ifDescr'] ?? '', $match)) {
                $port['ifName'] = $match[1];
            }
        }

        return $ports;
    }
}
