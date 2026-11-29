<?php

namespace LibreNMS\OS;

class Wavence extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withoutNullPortNames(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = $this->withoutNullPortNames(parent::pollPortRows($knownPorts, $selected));
        $map = ['ifHCInOctets' => 'ethAggrMaintRxTRCO', 'ifHCOutOctets' => 'ethAggrMaintTxTTO',
            'ifInErrors' => 'ethAggrMaintRxTRSEF', 'ifInDiscards' => 'ethAggrMaintRxTDF', 'ifOutDiscards' => 'ethAggrMaintTxTDF'];
        $counters = $this->portTable(array_map(fn ($oid) => "OPTICSIM-ETHPM-MIB::$oid", $map));
        foreach ($ports as $index => &$port) {
            if (($port['ifType'] ?? '') === 'ethernetCsmacd') {
                $port = $this->mapPortFields($counters[$index] ?? [], $map) + $port;
            }
        }

        return $ports;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @return array<array-key, array<string, mixed>>
     */
    private function withoutNullPortNames(array $ports): array
    {
        foreach ($ports as &$port) {
            foreach (['ifName', 'ifAlias'] as $field) {
                if (($port[$field] ?? '') === 'NULL') {
                    unset($port[$field]);
                }
            }
        }

        return $ports;
    }
}
