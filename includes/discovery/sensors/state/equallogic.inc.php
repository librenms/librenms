<?php

/*
 * LibreNMS
 *
 * Copyright (c) 2016 Peter TKATCHENKO https://github.com/Peter2121/
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\SensorType;
use LibreNMS\Util\Number;

$member_names = [];
$oids_names = snmp_walk($device, 'eqlMemberName', '-OQn', 'EQLMEMBER-MIB', 'equallogic');
foreach (explode("\n", (string) $oids_names) as $name_line) {
    $name_line = trim($name_line);
    if (! empty($name_line) && str_contains($name_line, ' = ')) {
        [$name_oid, $member_name] = explode(' = ', $name_line, 2);
        $name_parts = explode('.', $name_oid);
        $member_names[$name_parts[count($name_parts) - 1]] = trim($member_name, '" ');
    }
}

$oids = snmp_walk($device, 'eqlMemberHealthStatus', '-OQne', 'EQLMEMBER-MIB', 'equallogic');

Log::debug('Health oids:');
Log::debug($oids . "\n");

if (! empty($oids)) {
    $state_name = 'eqlMemberHealthStatus';
    $states = [
        ['value' => 0, 'generic' => 3, 'descr' => 'unknown'],
        ['value' => 1, 'generic' => 0, 'descr' => 'normal'],
        ['value' => 2, 'generic' => 1, 'descr' => 'warning'],
        ['value' => 3, 'generic' => 2, 'descr' => 'critical'],
    ];
    create_state_index($state_name, $states);

    foreach (explode("\n", (string) $oids) as $data) {
        $data = trim($data);
        if (! empty($data)) {
            [$oid, $current] = explode(' = ', $data, 2);
            $split_oid = explode('.', $oid);
            $num_index = $split_oid[count($split_oid) - 1];
            $index = (int) Number::cast($num_index);
            $descr = isset($member_names[$num_index]) ? $member_names[$num_index] . ' - Health' : 'Health';
            $low_limit = 0.5;
            $high_limit = 2.5;
            discover_sensor(null, SensorType::State, $device, $oid, $index, $state_name, $descr, 1, 1, $low_limit, $low_limit, $high_limit, $high_limit, $current);
        }
    }
}

$oids1 = snmp_walk($device, 'eqlMemberHealthDetailsPowerSupplyName', '-OQn', 'EQLMEMBER-MIB', 'equallogic');

Log::debug('PowerSupplyName oids:');
Log::debug($oids1 . "\n");

$base_oid = '.1.3.6.1.4.1.12740.2.1.8.1.3.1.'; // eqlMemberHealthDetailsPowerSupplyCurrentState

if (! empty($oids1)) {
    $state_name = 'eqlMemberPowerSupplyCurrentState';
    $states = [
        ['value' => 1, 'generic' => 0, 'descr' => 'on-and-operating'],
        ['value' => 2, 'generic' => 1, 'descr' => 'no-ac-power'],
        ['value' => 3, 'generic' => 2, 'descr' => 'failed-or-no-data'],
    ];
    create_state_index($state_name, $states);

    foreach (explode("\n", (string) $oids1) as $data) {
        $data = trim($data);
        if (! empty($data)) {
            [$oid, $descr] = explode(' = ', $data, 2);
            $split_oid = explode('.', $oid);
            $psu_index = (int) Number::cast($split_oid[count($split_oid) - 1]);
            $member_id = $split_oid[count($split_oid) - 2];
            $num_index = $member_id . '.' . $psu_index;
            $oid = $base_oid . $num_index;
            $extra = snmp_get($device, $oid, '-OQne', 'EQLMEMBER-MIB', 'equallogic');

            Log::debug($extra);

            if (! empty($extra)) {
                [, $pstatus] = explode(' = ', trim($extra), 2) + [null, $extra];
                $pstatus = (int) trim((string) $pstatus);
                $index = $member_id . '.' . (100 + $psu_index);
                $psu_descr = isset($member_names[$member_id]) ? $member_names[$member_id] . ' - ' . $descr : $descr;
                $low_limit = 0.5;
                $high_limit = 1.5;
                discover_sensor(null, SensorType::State, $device, $oid, $index, $state_name, $psu_descr, 1, 1, $low_limit, $low_limit, $high_limit, $high_limit, $pstatus);
            }
        }
    }
}

$oids_disks = snmp_walk($device, 'eqlDiskSerialNumber', '-OQn', 'EQLDISK-MIB', 'equallogic');

Log::debug('Disk Serials oids:' . PHP_EOL);
Log::debug($oids_disks . "\n");

$disks_base_oid = '.1.3.6.1.4.1.12740.3.1.1.1.8.1.'; // eqlDiskStatus

if (! empty($oids_disks)) {
    $state_name = 'eqlDiskStatus';
    $states = [
        ['value' => 1, 'generic' => 0, 'descr' => 'on-line'],
        ['value' => 2, 'generic' => 0, 'descr' => 'spare'],
        ['value' => 3, 'generic' => 2, 'descr' => 'failed'],
        ['value' => 4, 'generic' => 1, 'descr' => 'off-line'],
        ['value' => 5, 'generic' => 1, 'descr' => 'alt-sig'],
        ['value' => 6, 'generic' => 2, 'descr' => 'too-small'],
        ['value' => 7, 'generic' => 0, 'descr' => 'history-of-failures'],
        ['value' => 8, 'generic' => 1, 'descr' => 'unsupported-version'],
    ];
    create_state_index($state_name, $states);

    foreach (explode("\n", (string) $oids_disks) as $data) {
        $data = trim($data);
        if (! empty($data)) {
            [$oid, $descr] = explode(' = ', $data, 2);
            $split_oid = explode('.', $oid);
            $disk_index = $split_oid[count($split_oid) - 1];
            $member_id = $split_oid[count($split_oid) - 2];
            $num_index = $member_id . '.' . $disk_index;
            $oid = $disks_base_oid . $num_index;
            $extra = snmp_get($device, $oid, '-OQne', 'EQLDISK-MIB', 'equallogic');
            Log::debug($extra);
            if (! empty($extra)) {
                [, $pstatus] = explode(' = ', trim($extra), 2) + [null, $extra];
                $pstatus = (int) trim((string) $pstatus);
                $index = 'eqlDiskStatus.' . $num_index;
                $disk_descr = "Disk $disk_index - " . trim($descr, '" ');
                if (isset($member_names[$member_id])) {
                    $disk_descr = $member_names[$member_id] . ' - ' . $disk_descr;
                }
                $low_limit = 0.5;
                $high_limit = 1.5;
                discover_sensor(null, SensorType::State, $device, $oid, $index, $state_name, $disk_descr, 1, 1, $low_limit, $low_limit, $high_limit, $high_limit, $pstatus);
            }
        }
    }
}
