<?php

/**
 * ./includes/polling/os/sonus-sbc.inc.php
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

$EthPortSpeed = [
    '1' => '10000000',
    '2' => '100000000',
    '3' => '1000000000',
    '4' => 'unknown',
    '5' => '10000000000',
    '6' => '0',
    '7' => '2500000000',
    '8' => '5000000000',
    '9' => '20000000000',
    '10' => '25000000000',
    '11' => '40000000000',
    '12' => '50000000000',
    '13' => '56000000000',
    '14' => '100000000000',
    '15' => '200000000000',
];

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

/**
 * Build a textual string index, e.g. ('CE01', 'pkt0') -> "CE01"."pkt0"
 */
$stringIndex = static fn (string ...$names): string => '"' . implode('"."', $names) . '"';

foreach ($snmp['speed_group'] as $device_text => $device_ports) {
    foreach ($device_ports as $port_text => $data) {
        $index = $lastAsciiDigit($device_text) * 100 + $lastAsciiDigit($device_text) * 10 + $lastAsciiDigit($port_text);
        $suffix = $stringIndex($device_text, $port_text);
        $prg_suffix = $stringIndex($device_text, 'prg_' . $port_text);

        $port_stats[$index]['ifDescr'] = $device_text . '/' . $port_text;
        $port_stats[$index]['ifSpeed'] = $EthPortSpeed[(string) $data['SONUS-PORT::sonusEthernetPortPacketPortStatusNegotiatedSpeed']];

        $phy_status = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPortRedundancyGroupStatusState.' . $prg_suffix)->value();
        $redundancy_status = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPortRedundancyGroupStatusVmRedundancyMode.' . $prg_suffix)->value();
        $port_stats[$index]['ifAdminStatus'] = ($phy_status == 1 && $redundancy_status == 2) ? 'up' : 'down';
        $port_stats[$index]['ifOperStatus'] = $port_stats[$index]['ifAdminStatus'];

        $port_stats[$index]['ifOutOctets'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketPortStatusAvgTxActualBW.' . $suffix)->value();
        $port_stats[$index]['ifInOctets'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketPortStatusAvgRxActualBW.' . $suffix)->value();
    }
}

foreach ($snmp['ports_group'] as $port_text => $data) {
    $index = 10 * $lastAsciiDigit($port_text);
    $suffix = $stringIndex($port_text);
    $port_stats[$index]['ifDescr'] = $port_text;

    $port_stats[$index]['ifOutOctets'] = $data['SONUS-PORT::sonusEthernetPortPacketStatisticsTxBytes'];
    $port_stats[$index]['ifInOctets'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsRxBytes.' . $suffix)->value();

    $port_stats[$index]['ifOutUcastPkts'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsTxPackets.' . $suffix)->value();
    $port_stats[$index]['ifInUcastPkts'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsRxPackets.' . $suffix)->value();

    $port_stats[$index]['ifOutErrors'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsTxErrors.' . $suffix)->value();
    $port_stats[$index]['ifInErrors'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsRxErrors.' . $suffix)->value();

    $port_stats[$index]['ifOutDiscards'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsTxDropped.' . $suffix)->value();
    $port_stats[$index]['ifInDiscards'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPacketStatisticsRxDropped.' . $suffix)->value();

    // A logical port is up when at least one member of its redundancy group (active CE) is up.
    $up = false;
    foreach ($port_stats as $stats) {
        if (str_ends_with((string) ($stats['ifDescr'] ?? ''), '/' . $port_text) && ($stats['ifOperStatus'] ?? null) === 'up') {
            $up = true;
            break;
        }
    }

    $port_stats[$index]['ifAdminStatus'] = $up ? 'up' : 'down';
    $port_stats[$index]['ifOperStatus'] = $port_stats[$index]['ifAdminStatus'];
}

foreach ($snmp['mgmt_group'] as $device_text => $device_ports) {
    foreach ($device_ports as $port_text => $data) {
        $index = $lastAsciiDigit($device_text) * 10 + $lastAsciiDigit($port_text);
        $suffix = $stringIndex($device_text, $port_text);
        $prg_suffix = $stringIndex($device_text, 'prg_' . $port_text);

        $port_stats[$index]['ifDescr'] = $device_text . '/' . $port_text;
        $port_stats[$index]['ifSpeed'] = $EthPortSpeed[(string) $data['SONUS-PORT::sonusEthernetPortMgmtPortStatusNegotiatedSpeed']];

        $phy_status = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPortRedundancyGroupStatusState.' . $prg_suffix)->value();
        $redundancy_status = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortPortRedundancyGroupStatusVmRedundancyMode.' . $prg_suffix)->value();
        $port_stats[$index]['ifAdminStatus'] = ($phy_status == 1 && $redundancy_status == 2) ? 'up' : 'down';
        $port_stats[$index]['ifOperStatus'] = $port_stats[$index]['ifAdminStatus'];

        $port_stats[$index]['ifOutOctets'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortMgmtPortStatusTxActualBandwidth.' . $suffix)->value();
        $port_stats[$index]['ifInOctets'] = SnmpQuery::device($deviceModel)->get('SONUS-PORT::sonusEthernetPortMgmtPortStatusRxActualBandwidth.' . $suffix)->value();
    }
}

foreach ($snmp['ctx_if'] as $context_text => $groups) {
    foreach ($groups as $group_text => $interfaces) {
        foreach ($interfaces as $port_text => $data) {
            $index = $lastAsciiDigit($port_text);
            $suffix = $stringIndex($context_text, $group_text, $port_text);

            $port_stats[$index]['ifDescr'] = $port_text;

            $oper_status = SnmpQuery::device($deviceModel)->get('SONUS-ADDRESS-CONTEXT::sonusAddressContextIpInterfaceGroupIpInterfaceStatusOperState.' . $suffix)->value();

            if ($oper_status == 0) {
                $port_stats[$index]['ifAdminStatus'] = null;
                $port_stats[$index]['ifOperStatus'] = null;
            } elseif ($oper_status == 1) {
                $port_stats[$index]['ifAdminStatus'] = 'up';
                $port_stats[$index]['ifOperStatus'] = 'down';
            } elseif ($oper_status == 2) {
                $port_stats[$index]['ifAdminStatus'] = 'down';
                $port_stats[$index]['ifOperStatus'] = 'down';
            } elseif ($oper_status == 6) {
                $port_stats[$index]['ifAdminStatus'] = 'up';
                $port_stats[$index]['ifOperStatus'] = 'up';
            }

            $port_stats[$index]['ifInUcastPkts'] = $data['SONUS-ADDRESS-CONTEXT::sonusAddressContextIpInterfaceGroupIpInterfaceStatusRxPackets'];
            $port_stats[$index]['ifOutUcastPkts'] = SnmpQuery::device($deviceModel)->get('SONUS-ADDRESS-CONTEXT::sonusAddressContextIpInterfaceGroupIpInterfaceStatusTxPackets.' . $suffix)->value();
        }
    }
}
