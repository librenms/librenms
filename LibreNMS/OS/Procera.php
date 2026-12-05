<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class Procera extends Shared\Unix
{
    /**
     * @author     Paul Heinrichs <pdheinrichs@gmail.com>
     * @copyright  2017 Paul Heinrichs
     */
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $packetLogicPorts = $this->packetLogicPorts(['PACKETLOGIC-CHANNEL-MIB::channelName', 'PACKETLOGIC-CHANNEL-MIB::channelActive', 'PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia']);

        return array_values(array_column([...$ports, ...$packetLogicPorts], null, 'ifIndex'));
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $packetLogicPorts = $this->packetLogicPorts(['PACKETLOGIC-CHANNEL-MIB::channelName', 'PACKETLOGIC-CHANNEL-MIB::channelActive', 'PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia', 'PACKETLOGIC-CHANNEL-MIB::netDeviceTable']);

        return PortRows::forKnownPorts(array_values(array_column([...$ports, ...$packetLogicPorts], null, 'ifIndex')), $knownPorts);
    }

    /**
     * @param  list<string>  $oids
     * @return array<array-key, array<string, mixed>>
     */
    private function packetLogicPorts(array $oids): array
    {
        return SnmpQuery::walk($oids)->throwIfFailed()
            ->mapTable(function (array $row, string $index) {
                if (! isset($row['PACKETLOGIC-CHANNEL-MIB::channelName'])) {
                    return null;
                }
                $mode = (int) ($row['PACKETLOGIC-CHANNEL-MIB::channelInternalNegotiatedMedia'] ?? 0);
                $name = $row['PACKETLOGIC-CHANNEL-MIB::channelName'] . ' Internal';

                return [
                    'ifIndex' => (int) $index,
                    'ifName' => $name,
                    'ifDescr' => $name,
                    'ifType' => 'ethernetCsmacd',
                    'ifConnectorPresent' => $mode ? 'true' : 'false',
                    'ifOperStatus' => ($row['PACKETLOGIC-CHANNEL-MIB::channelActive'] ?? 0) == 1 ? 'up' : 'down',
                    'ifDuplex' => match ($mode) {
                        0 => null,
                        1, 3 => 'halfDuplex',
                        default => 'fullDuplex',
                    },
                    'ifSpeed' => [0, 10000000, 10000000, 100000000, 100000000, 1000000000, 10000000000][$mode] ?? null,
                ] + PortRows::mapFields($row, [
                    'ifInOctets' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxBytes',
                    'ifOutOctets' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxBytes',
                    'ifInUcastPkts' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxPackets',
                    'ifOutUcastPkts' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxPackets',
                    'ifInErrors' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalRxErrors',
                    'ifOutErrors' => 'PACKETLOGIC-CHANNEL-MIB::channelInternalTxErrors',
                ]);
            })->filter()->values()->all();
    }
}
