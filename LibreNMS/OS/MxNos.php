<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class MxNos extends Generic
{
    protected function modifyPortData(array $rows): array
    {
        $moxa = SnmpQuery::walk(['MOXA-TCST-MIB::tcstStatGroupTable', 'MOXA-PORT-MIB::portConfigDescription'])->throwIfFailed()->valuesByIndex();
        foreach ($moxa as $index => $values) {
            $vendor = IfMibParser::map($values, [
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
            foreach (array_intersect_key(IfMibParser::HIGH_CAPACITY_COUNTERS, $vendor) as $highCapacity) {
                unset($rows[$index][$highCapacity]);
            }
            $rows[$index] = $vendor + ($rows[$index] ?? []);
        }

        return $rows;
    }
}
