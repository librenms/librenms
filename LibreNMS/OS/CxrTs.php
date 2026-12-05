<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\PortRows;
use SnmpQuery;

class CxrTs extends Generic
{
    /**
     * @author     PipoCanaja <PipoCanaja@gmail.com>
     * @copyright  PipoCanaja 2018
     */
    public function discoverPorts(): array
    {
        $ports = parent::discoverPorts();
        $rows = SnmpQuery::enumStrings()->walk('CXR-TS-MIB::portTable')->throwIfFailed()->valuesByIndex();

        return $this->withSerialPorts($ports, $rows);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        $ports = parent::pollPorts($knownPorts, $selected);
        $oids = ['CXR-TS-MIB::portTable', 'CXR-TS-MIB::portStatsTable'];

        $rows = SnmpQuery::enumStrings()->walk($oids)->throwIfFailed()->valuesByIndex();

        return PortRows::forKnownPorts($this->withSerialPorts($ports, $rows), $knownPorts);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $ports
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<array-key, array<string, mixed>>
     */
    private function withSerialPorts(array $ports, array $rows): array
    {
        $ports = array_column($ports, null, 'ifIndex');
        foreach ($rows as $index => $row) {
            $alias = "Port $index, " . implode(', ', [$row['CXR-TS-MIB::terminalType'] ?? '', $row['CXR-TS-MIB::mode'] ?? '', trim(($row['CXR-TS-MIB::baudRate'] ?? '') . ' ' . ($row['CXR-TS-MIB::nbParStop'] ?? ''))]);
            foreach (['Alias' => ['CXR-TS-MIB::aliasIpAddress', 'CXR-TS-MIB::tcpPort'], 'Remote' => ['CXR-TS-MIB::remoteIpAddress', 'CXR-TS-MIB::remoteTcpPort']] as $label => [$ip, $tcp]) {
                if (isset($row[$ip], $row[$tcp]) && $row[$ip] !== '0.0.0.0') {
                    $alias .= ", $label IP: " . $row[$ip] . ':' . $row[$tcp];
                }
            }
            $ifIndex = 1000 + $index;
            $ports[$ifIndex] = [
                'ifIndex' => $ifIndex,
                'ifName' => "Serial$index",
                'ifDescr' => "SerialPort$index",
                'ifType' => 'rs232',
                'ifAlias' => $alias,
                'ifOperStatus' => 'up',
                'ifAdminStatus' => 'up',
                'ifSpeed' => preg_replace('/[^0-9.]/', '', $row['CXR-TS-MIB::baudRate'] ?? '')]
                + PortRows::mapFields($row, ['ifInOctets' => 'CXR-TS-MIB::bytesReceiveFromV24', 'ifOutOctets' => 'CXR-TS-MIB::bytesSendToV24']);
        }

        return array_values($ports);
    }
}
