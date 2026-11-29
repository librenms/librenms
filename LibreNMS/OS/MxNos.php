<?php

namespace LibreNMS\OS;

class MxNos extends Generic
{
    protected function discoverPortRows(): array
    {
        return $this->withMoxaPortData(parent::discoverPortRows(), ['MOXA-PORT-MIB::portConfigDescription']);
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $ports = parent::pollPortRows($knownPorts, $selected);
        $oids = ['MOXA-TCST-MIB::tcstStatGroupTable'];
        if ($this->portAssociationMode() === 'ifAlias') {
            $oids[] = 'MOXA-PORT-MIB::portConfigDescription';
        }

        return $this->withMoxaPortData($ports, $oids);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  list<string>  $oids
     * @return array<array-key, array<string, mixed>>
     */
    private function withMoxaPortData(array $ports, array $oids): array
    {
        foreach ($this->portTable($oids) as $index => $row) {
            $ports[$index] = $this->mapPortFields($row, [
                'ifInOctets' => 'tcstStatRxTotalOctets',
                'ifInUcastPkts' => 'tcstStatRxUnicastPackets',
                'ifInNUcastPkts' => 'tcstStatRxMulticastPackets',
                'ifHCInBroadcastPkts' => 'tcstStatRxBroadcastPackets',
                'ifInErrors' => 'tcstStatRxErrorsPackets',
                'ifInDiscards' => 'tcstStatRxUnknownProtosPackets',
                'ifOutOctets' => 'tcstStatTxTotalOctets',
                'ifOutUcastPkts' => 'tcstStatTxUnicastPackets',
                'ifOutNUcastPkts' => 'tcstStatTxMulticastPackets',
                'ifHCOutBroadcastPkts' => 'tcstStatTxBroadcastPackets',
                'ifOutErrors' => 'tcstStatTxErrorsPackets',
                'ifOutDiscards' => 'tcstStatTxDiscardsPackets',
                'ifAlias' => 'portConfigDescription',
            ]) + ($ports[$index] ?? []);
        }

        return $ports;
    }
}
