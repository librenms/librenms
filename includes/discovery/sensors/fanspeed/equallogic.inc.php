<?php

use LibreNMS\Enum\SensorType;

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

$oids = snmp_walk($device, 'eqlMemberHealthDetailsFanName', '-OQn', 'EQLMEMBER-MIB', 'equallogic');

d_echo($oids . "\n");
if (! empty($oids)) {
    echo 'EQLCONTROLLER-MIB ';
    foreach (explode("\n", (string) $oids) as $data) {
        $data = trim($data);
        if (! empty($data)) {
            [$oid, $descr] = explode(' = ', $data, 2);
            $split_oid = explode('.', $oid);
            $sensor_id = (int) $split_oid[count($split_oid) - 1];
            $member_id = $split_oid[count($split_oid) - 2];
            $num_index = $member_id . '.' . $sensor_id;
            $base_oid = '.1.3.6.1.4.1.12740.2.1.7.1.3.1.';
            $oid = $base_oid . $num_index;
            $extra = snmp_get_multi($device, "eqlMemberHealthDetailsFanValue.1.$num_index eqlMemberHealthDetailsFanCurrentState.1.$num_index eqlMemberHealthDetailsFanHighCriticalThreshold.1.$num_index eqlMemberHealthDetailsFanHighWarningThreshold.1.$num_index eqlMemberHealthDetailsFanLowCriticalThreshold.1.$num_index eqlMemberHealthDetailsFanLowWarningThreshold.1.$num_index", '-OQUs', 'EQLMEMBER-MIB', 'equallogic');
            if (! empty($extra)) {
                $keys = array_keys($extra);
                $fanspeed = $extra[$keys[0]]['eqlMemberHealthDetailsFanValue'];
                $low_limit = $extra[$keys[0]]['eqlMemberHealthDetailsFanLowCriticalThreshold'];
                $low_warn = $extra[$keys[0]]['eqlMemberHealthDetailsFanLowWarningThreshold'];
                $high_limit = $extra[$keys[0]]['eqlMemberHealthDetailsFanHighCriticalThreshold'];
                $high_warn = $extra[$keys[0]]['eqlMemberHealthDetailsFanHighWarningThreshold'];
                $index = $member_id . '.' . (100 + $sensor_id);
                $fan_descr = isset($member_names[$member_id]) ? $member_names[$member_id] . ' - ' . $descr : $descr;

                if ($extra[$keys[0]]['eqlMemberHealthDetailsFanCurrentState'] != 'unknown') {
                    discover_sensor(null, SensorType::Fanspeed, $device, $oid, $index, 'snmp', $fan_descr, 1, 1, $low_limit, $low_warn, $high_warn, $high_limit, $fanspeed);
                }
            }
        }
    }
}
