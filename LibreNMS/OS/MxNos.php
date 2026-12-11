<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class MxNos extends Generic
{
    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();
        $moxa = SnmpQuery::walk('MOXA-PORT-MIB::portConfigDescription')->throwIfFailed()->valuesByIndex();

        return $this->withMoxaPortData($rows, $moxa);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $moxa = SnmpQuery::walk(['MOXA-TCST-MIB::tcstStatGroupTable', 'MOXA-PORT-MIB::portConfigDescription'])->throwIfFailed()->valuesByIndex();

        return $this->withMoxaPortData($rows, $moxa);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<array-key, array<string, mixed>>  $moxa
     * @return array<int, array<string, mixed>>
     */
    private function withMoxaPortData(array $rows, array $moxa): array
    {
        foreach ($moxa as $index => $values) {
            $vendor = IfMibRow::map($values, [
                'ifInOctets' => 'MOXA-TCST-MIB::tcstStatRxTotalOctets',
                'ifInUcastPkts' => 'MOXA-TCST-MIB::tcstStatRxUnicastPackets',
                'ifInNUcastPkts' => 'MOXA-TCST-MIB::tcstStatRxNonUnicastPackets',
                'ifInMulticastPkts' => 'MOXA-TCST-MIB::tcstStatRxMulticastPackets',
                'ifInBroadcastPkts' => 'MOXA-TCST-MIB::tcstStatRxBroadcastPackets',
                'ifInErrors' => 'MOXA-TCST-MIB::tcstStatRxErrorsPackets',
                'ifInUnknownProtos' => 'MOXA-TCST-MIB::tcstStatRxUnknownProtosPackets',
                'ifOutOctets' => 'MOXA-TCST-MIB::tcstStatTxTotalOctets',
                'ifOutUcastPkts' => 'MOXA-TCST-MIB::tcstStatTxUnicastPackets',
                'ifOutNUcastPkts' => 'MOXA-TCST-MIB::tcstStatTxNonUnicastPackets',
                'ifOutMulticastPkts' => 'MOXA-TCST-MIB::tcstStatTxMulticastPackets',
                'ifOutBroadcastPkts' => 'MOXA-TCST-MIB::tcstStatTxBroadcastPackets',
                'ifOutErrors' => 'MOXA-TCST-MIB::tcstStatTxErrorsPackets',
                'ifOutDiscards' => 'MOXA-TCST-MIB::tcstStatTxDiscardsPackets',
                'ifAlias' => 'MOXA-PORT-MIB::portConfigDescription',
            ]);
            // Prefer TCST when reported. Some MX-NOS interfaces expose frozen IF-MIB counters.
            foreach (array_intersect_key(IfMibRow::HIGH_CAPACITY_COUNTERS, $vendor) as $highCapacity) {
                unset($rows[$index][$highCapacity]);
            }
            $rows[$index] = $vendor + ($rows[$index] ?? []);
        }

        return $rows;
    }
}
