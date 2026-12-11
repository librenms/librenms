<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class Procera extends Shared\Unix
{
    /**
     * @author     Paul Heinrichs <pdheinrichs@gmail.com>
     * @copyright  2017 Paul Heinrichs
     */
    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();

        return array_replace($rows, $this->packetLogicPorts(['PACKETLOGIC-CHANNEL-MIB::channelName', 'PACKETLOGIC-CHANNEL-MIB::channelActive', 'PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia']));
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);

        return array_replace($rows, $this->packetLogicPorts(['PACKETLOGIC-CHANNEL-MIB::channelName', 'PACKETLOGIC-CHANNEL-MIB::channelActive', 'PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia', 'PACKETLOGIC-CHANNEL-MIB::netDeviceTable']));
    }

    /**
     * @param  list<string>  $oids
     * @return array<int, array<string, mixed>>
     */
    private function packetLogicPorts(array $oids): array
    {
        $rows = [];
        foreach (SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex() as $index => $values) {
            if (! isset($values['PACKETLOGIC-CHANNEL-MIB::channelName'])) {
                continue;
            }
            $mode = (int) ($values['PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia'] ?? 0);
            $name = $values['PACKETLOGIC-CHANNEL-MIB::channelName'] . ' Internal';
            $rows[(int) $index] = [
                'ifName' => $name,
                'ifDescr' => $name,
                'ifType' => 'ethernetCsmacd',
                'ifConnectorPresent' => $mode ? 'true' : 'false',
                'ifOperStatus' => ($values['PACKETLOGIC-CHANNEL-MIB::channelActive'] ?? 0) == 1 ? 'up' : 'down',
                'ifDuplex' => match ($mode) {
                    0 => null,
                    1, 3 => 'halfDuplex',
                    default => 'fullDuplex',
                },
                'ifSpeed' => [0, 10000000, 10000000, 100000000, 100000000, 1000000000, 10000000000][$mode] ?? null,
            ] + IfMibRow::map($values, [
                'ifInOctets' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxBytes',
                'ifOutOctets' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxBytes',
                'ifInUcastPkts' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxPackets',
                'ifOutUcastPkts' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxPackets',
                'ifInErrors' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxErrors',
                'ifOutErrors' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxErrors',
            ]);
        }

        return $rows;
    }
}
