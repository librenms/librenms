<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class ExalinkFusion extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->fusionPortRows();
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        return $this->fusionPortRows();
    }

    /** @return array<int, array<string, mixed>> */
    private function fusionPortRows(): array
    {
        $rows = [];
        SnmpQuery::enumStrings()
            ->walk('EXALINK-FUSION-MIB::fusionPortTable')->throwIfFailed()
            ->mapTable(function (array $values, string $lineCard, ?string $portNumber = null, string ...$extraIndexes) use (&$rows): void {
                if ($portNumber === null || $extraIndexes || ! isset($values['EXALINK-FUSION-MIB::fusionPortName'])) {
                    return;
                }
                $index = ((int) ltrim($lineCard, '"') - 1) * 16 + (int) rtrim($portNumber, '"');
                $rows[$index] = [
                    'ifName' => $values['EXALINK-FUSION-MIB::fusionPortName'],
                    'ifDescr' => $values['EXALINK-FUSION-MIB::fusionPortName'],
                    'ifType' => 'ethernetCsmacd',
                    'ifOperStatus' => ($values['EXALINK-FUSION-MIB::fusionPortHasSignal'] ?? '') === 'true' ? 'up' : 'down',
                    'ifAdminStatus' => ($values['EXALINK-FUSION-MIB::fusionPortEnabled'] ?? '') === 'true' ? 'up' : 'down',
                ] + IfMibRow::map($values, [
                    'ifAlias' => 'EXALINK-FUSION-MIB::fusionPortAlias',
                    'ifHighSpeed' => 'EXALINK-FUSION-MIB::fusionPortSpeed',
                    'ifHCInOctets' => 'EXALINK-FUSION-MIB::fusionPortRXBytes',
                    'ifHCOutOctets' => 'EXALINK-FUSION-MIB::fusionPortTXBytes',
                    'ifInErrors' => 'EXALINK-FUSION-MIB::fusionPortRXErrors',
                    'ifConnectorPresent' => 'EXALINK-FUSION-MIB::fusionPortPresent',
                ]);
            });

        return $rows;
    }
}
