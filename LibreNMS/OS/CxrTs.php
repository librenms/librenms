<?php

namespace LibreNMS\OS;

use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class CxrTs extends Generic
{
    /**
     * @author     PipoCanaja <PipoCanaja@gmail.com>
     * @copyright  PipoCanaja 2018
     */
    protected function modifyPortData(array $rows): array
    {
        $serial = SnmpQuery::enumStrings()->walk(['CXR-TS-MIB::portTable', 'CXR-TS-MIB::portStatsTable'])->throwIfFailed()->valuesByIndex();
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
            ] + IfMibParser::map($values, ['ifInOctets' => 'CXR-TS-MIB::bytesReceiveFromV24', 'ifOutOctets' => 'CXR-TS-MIB::bytesSendToV24']);
        }

        return $rows;
    }
}
