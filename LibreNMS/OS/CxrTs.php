<?php

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class CxrTs extends Generic
{
    /**
     * @author     PipoCanaja <PipoCanaja@gmail.com>
     * @copyright  PipoCanaja 2018
     */
    protected function discoverPortRows(): array
    {
        $rows = parent::discoverPortRows();
        $serial = SnmpQuery::enumStrings()->walk('CXR-TS-MIB::portTable')->throwIfFailed()->valuesByIndex();

        return $this->withSerialPorts($rows, $serial);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        $rows = parent::pollPortRows($ports, $selected);
        $serial = SnmpQuery::enumStrings()->walk(['CXR-TS-MIB::portTable', 'CXR-TS-MIB::portStatsTable'])->throwIfFailed()->valuesByIndex();

        return $this->withSerialPorts($rows, $serial);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<array-key, array<string, mixed>>  $serial
     * @return array<int, array<string, mixed>>
     */
    private function withSerialPorts(array $rows, array $serial): array
    {
        foreach ($serial as $index => $values) {
            $alias = "Port $index, " . implode(', ', [$values['CXR-TS-MIB::terminalType'] ?? '', $values['CXR-TS-MIB::mode'] ?? '', trim(($values['CXR-TS-MIB::baudRate'] ?? '') . ' ' . ($values['CXR-TS-MIB::nbParStop'] ?? ''))]);
            foreach (['Alias' => ['CXR-TS-MIB::aliasIpAddress', 'CXR-TS-MIB::tcpPort'], 'Remote' => ['CXR-TS-MIB::remoteIpAddress', 'CXR-TS-MIB::remoteTcpPort']] as $label => [$ip, $tcp]) {
                if (isset($values[$ip], $values[$tcp]) && $values[$ip] !== '0.0.0.0') {
                    $alias .= ", $label IP: " . $values[$ip] . ':' . $values[$tcp];
                }
            }
            $rows[1000 + (int) $index] = [
                'ifName' => "Serial$index",
                'ifDescr' => "SerialPort$index",
                'ifType' => 'rs232',
                'ifAlias' => $alias,
                'ifOperStatus' => 'up',
                'ifAdminStatus' => 'up',
                'ifSpeed' => preg_replace('/[^0-9.]/', '', $values['CXR-TS-MIB::baudRate'] ?? ''),
            ] + IfMibRow::map($values, ['ifInOctets' => 'CXR-TS-MIB::bytesReceiveFromV24', 'ifOutOctets' => 'CXR-TS-MIB::bytesSendToV24']);
        }

        return $rows;
    }
}
