<?php

/**
 * ./includes/discovery/os/sonus-sbc.inc.php
 *
 * LibreNMS ports module for Sonus SBC
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Sofia El Khalifi
 * @author     Sofia El Khalifi <sofia.elkhalifi@netsf.fr>
 */
$deviceModel = DeviceCache::get($device['device_id']);

$snmp = [
    'ports_group' => SnmpQuery::device($deviceModel)->walk('SONUS-PORT::sonusEthernetPortPacketStatisticsTxBytes')->table(1),
    'mgmt_group' => SnmpQuery::device($deviceModel)->walk('SONUS-PORT::sonusEthernetPortMgmtPortStatusNegotiatedSpeed')->table(2),
    'speed_group' => SnmpQuery::device($deviceModel)->walk('SONUS-PORT::sonusEthernetPortPacketPortStatusNegotiatedSpeed')->table(2),
    'ctx_if' => SnmpQuery::device($deviceModel)->walk('SONUS-ADDRESS-CONTEXT::sonusAddressContextIpInterfaceGroupIpInterfaceStatusRxPackets')->table(3),
];

/**
 * Last digit of the ascii code of the last character, e.g. 'pkt0' -> ord('0') = 48 -> 8
 */
$lastAsciiDigit = static fn (string $text): int => ord(substr($text, -1)) % 10;

foreach ($snmp['speed_group'] as $device_text => $device_ports) {
    foreach (array_keys($device_ports) as $port_text) {
        $index = $lastAsciiDigit($device_text) * 100 + $lastAsciiDigit($device_text) * 10 + $lastAsciiDigit($port_text);

        $port_stats[$index]['ifDescr'] = $device_text . '/' . $port_text;
        $port_stats[$index]['ifAlias'] = $device_text . '/' . $port_text;
    }
}

foreach (array_keys($snmp['ports_group']) as $port_text) {
    $index = 10 * $lastAsciiDigit($port_text);
    $port_stats[$index]['ifDescr'] = $port_text;
    $port_stats[$index]['ifAlias'] = $port_text;
}

foreach ($snmp['mgmt_group'] as $device_text => $device_ports) {
    foreach (array_keys($device_ports) as $port_text) {
        $index = $lastAsciiDigit($device_text) * 10 + $lastAsciiDigit($port_text);

        $port_stats[$index]['ifDescr'] = $device_text . '/' . $port_text;
        $port_stats[$index]['ifAlias'] = $device_text . '/' . $port_text;
    }
}

foreach ($snmp['ctx_if'] as $groups) {
    foreach ($groups as $interfaces) {
        foreach (array_keys($interfaces) as $port_text) {
            $index = $lastAsciiDigit($port_text);

            $port_stats[$index]['ifDescr'] = $port_text;
            $port_stats[$index]['ifAlias'] = $port_text;
        }
    }
}
