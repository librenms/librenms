<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class ExalinkFusion extends Generic
{
    public function discoverPorts(): array
    {
        return $this->fusionPortRows();
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        return PortRows::forKnownPorts($this->fusionPortRows(), $knownPorts);
    }

    /** @return array<int, array<string, mixed>> */
    private function fusionPortRows(): array
    {
        return SnmpQuery::enumStrings()
            ->walk('EXALINK-FUSION-MIB::fusionPortTable')->throwIfFailed()
            ->mapTable(function (array $row, string $lineCard, ?string $portNumber = null, string ...$extraIndexes) {
                if ($portNumber === null || $extraIndexes || ! isset($row['EXALINK-FUSION-MIB::fusionPortName'])) {
                    return null;
                }
                $index = ((int) ltrim($lineCard, '"') - 1) * 16 + (int) rtrim($portNumber, '"');

                return [
                    'ifIndex' => $index,
                    'ifName' => $row['EXALINK-FUSION-MIB::fusionPortName'],
                    'ifDescr' => $row['EXALINK-FUSION-MIB::fusionPortName'],
                    'ifType' => 'ethernetCsmacd',
                    'ifOperStatus' => ($row['EXALINK-FUSION-MIB::fusionPortHasSignal'] ?? '') === 'true' ? 'up' : 'down',
                    'ifAdminStatus' => ($row['EXALINK-FUSION-MIB::fusionPortEnabled'] ?? '') === 'true' ? 'up' : 'down',
                ] + PortRows::mapFields($row, [
                    'ifAlias' => 'EXALINK-FUSION-MIB::fusionPortAlias',
                    'ifHighSpeed' => 'EXALINK-FUSION-MIB::fusionPortSpeed',
                    'ifHCInOctets' => 'EXALINK-FUSION-MIB::fusionPortRXBytes',
                    'ifHCOutOctets' => 'EXALINK-FUSION-MIB::fusionPortTXBytes',
                    'ifInErrors' => 'EXALINK-FUSION-MIB::fusionPortRXErrors',
                    'ifConnectorPresent' => 'EXALINK-FUSION-MIB::fusionPortPresent',
                ]);
            })->filter()->values()->all();
    }
}
