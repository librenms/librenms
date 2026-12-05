<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortMeasurement;
use LibreNMS\Ports\PortRows;
use SnmpQuery;

class MxNos extends Generic
{
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $rows = SnmpQuery::walk('MOXA-PORT-MIB::portConfigDescription')->throwIfFailed()->valuesByIndex();

        return $this->withMoxaPortData($ports, $rows);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $oids = ['MOXA-TCST-MIB::tcstStatGroupTable', 'MOXA-PORT-MIB::portConfigDescription'];

        $rows = SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex();

        return PortRows::forKnownPorts($this->withMoxaPortData($ports, $rows), $knownPorts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<array-key, array<string, mixed>>
     */
    private function withMoxaPortData(array $ports, array $rows): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        foreach ($rows as $index => $row) {
            $vendor = PortRows::mapFields($row, [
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
            foreach (array_intersect_key(PortMeasurement::HIGH_CAPACITY_COUNTERS, $vendor) as $hc) {
                unset($ports[$index][$hc]);
            }
            $ports[$index] = ['ifIndex' => (int) $index] + $vendor + ($ports[$index] ?? []);
        }

        return array_values($ports);
    }
}
