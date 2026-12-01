<?php

namespace LibreNMS\OS;

class Luminato extends Generic
{
    protected function portMetricColumns(): array
    {
        return [...parent::portMetricColumns(), 'ifConnectorPresent'];
    }

    protected function discoverPortRows(): array
    {
        return $this->withPortStatus(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withPortStatus(parent::pollPortRows($knownPorts, $selected));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withPortStatus(array $ports): array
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
