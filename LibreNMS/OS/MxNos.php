<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortInventory;

use LibreNMS\Ports\PortMeasurement;

class MxNos extends Generic
{
    public function discoverPorts(): PortInventory
    {
        $inventory = parent::discoverPorts();
        $rows = $this->portTable(['MOXA-PORT-MIB::portConfigDescription']);
        $ports = $this->withMoxaPortData($inventory->rows, $rows);

        return new PortInventory($ports, $inventory->complete && $rows !== [], $this->portAssociationMode());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);
        $oids = ['MOXA-TCST-MIB::tcstStatGroupTable'];
        if ($this->portAssociationMode() === 'ifAlias') {
            $oids[] = 'MOXA-PORT-MIB::portConfigDescription';
        }

        return $this->withMoxaPortData($ports, $this->portTable($oids));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<array-key, array<string, mixed>>
     */
    private function withMoxaPortData(array $ports, array $rows): array
    {
        foreach ($rows as $index => $row) {
            $vendor = $this->mapPortFields($row, [
                'ifInOctets' => 'tcstStatRxTotalOctets',
                'ifInUcastPkts' => 'tcstStatRxUnicastPackets',
                'ifInNUcastPkts' => 'tcstStatRxNonUnicastPackets',
                'ifInMulticastPkts' => 'tcstStatRxMulticastPackets',
                'ifInBroadcastPkts' => 'tcstStatRxBroadcastPackets',
                'ifInErrors' => 'tcstStatRxErrorsPackets',
                'ifInUnknownProtos' => 'tcstStatRxUnknownProtosPackets',
                'ifOutOctets' => 'tcstStatTxTotalOctets',
                'ifOutUcastPkts' => 'tcstStatTxUnicastPackets',
                'ifOutNUcastPkts' => 'tcstStatTxNonUnicastPackets',
                'ifOutMulticastPkts' => 'tcstStatTxMulticastPackets',
                'ifOutBroadcastPkts' => 'tcstStatTxBroadcastPackets',
                'ifOutErrors' => 'tcstStatTxErrorsPackets',
                'ifOutDiscards' => 'tcstStatTxDiscardsPackets',
                'ifAlias' => 'portConfigDescription',
            ]);
            // Prefer TCST when reported. Some MX-NOS interfaces expose frozen IF-MIB counters.
            foreach (array_intersect_key(PortMeasurement::HIGH_CAPACITY_COUNTERS, $vendor) as $hc) {
                unset($ports[$index][$hc]);
            }
            $ports[$index] = $vendor + ($ports[$index] ?? []);
        }

        return $ports;
    }
}
