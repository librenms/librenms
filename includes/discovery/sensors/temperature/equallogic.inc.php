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

$oids = snmp_walk($device, 'eqlMemberHealthDetailsTemperatureName', '-OQn', 'EQLMEMBER-MIB', 'equallogic');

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
            $base_oid = '.1.3.6.1.4.1.12740.2.1.6.1.3.1.';
            $oid = $base_oid . $num_index;
            $extra = snmp_get_multi($device, "eqlMemberHealthDetailsTemperatureValue.1.$num_index eqlMemberHealthDetailsTemperatureCurrentState.1.$num_index eqlMemberHealthDetailsTemperatureHighCriticalThreshold.1.$num_index eqlMemberHealthDetailsTemperatureHighWarningThreshold.1.$num_index eqlMemberHealthDetailsTemperatureLowCriticalThreshold.1.$num_index eqlMemberHealthDetailsTemperatureLowWarningThreshold.1.$num_index", '-OQUs', 'EQLMEMBER-MIB', 'equallogic');
            if (! empty($extra)) {
                $keys = array_keys($extra);
                $temperature = $extra[$keys[0]]['eqlMemberHealthDetailsTemperatureValue'];
                $low_limit = $extra[$keys[0]]['eqlMemberHealthDetailsTemperatureLowCriticalThreshold'];
                $low_warn = $extra[$keys[0]]['eqlMemberHealthDetailsTemperatureLowWarningThreshold'];
                $high_limit = $extra[$keys[0]]['eqlMemberHealthDetailsTemperatureHighCriticalThreshold'];
                $high_warn = $extra[$keys[0]]['eqlMemberHealthDetailsTemperatureHighWarningThreshold'];
                $index = $member_id . '.' . (100 + $sensor_id);
                $temp_descr = isset($member_names[$member_id]) ? $member_names[$member_id] . ' - ' . $descr : $descr;

                if ($extra[$keys[0]]['eqlMemberHealthDetailsTemperatureCurrentState'] != 'unknown') {
                    discover_sensor(null, SensorType::Temperature, $device, $oid, $index, 'snmp', $temp_descr, 1, 1, $low_limit, $low_warn, $high_warn, $high_limit, $temperature);
                }
            }
        }
    }
}
