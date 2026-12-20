<?php

use LibreNMS\Enum\SensorType;

$oids = snmp_walk($device, 'rptVoltage', '-OsqnU', 'HYTERA-REPEATER-MIB');
d_echo($oids);
if ($oids !== false) {
    echo 'HYTERA-REPEATER-MIB ';

    $divisor = 1;
    $type = 'hytera';

    foreach (explode("\n", (string) $oids) as $data) {
        $data = trim($data);
        if ($data) {
            [$oid,$descr] = explode(' ', $data, 2);
            $split_oid = explode('.', $oid);
            $index = $split_oid[count($split_oid) - 1];
            $descr = 'Voltage ' . $index;
            $oid = '.1.3.6.1.4.1.40297.1.2.1.2.1.' . $index;
            $voltage = hytera_h2f(str_replace('"', '', SnmpQuery::get($oid)->value()), 2);
            if ($voltage == -1) {
                continue; // no voltage reading, the RD620, RD625 and RD960 return -1
            }
            discover_sensor(null, SensorType::Voltage, $device, $oid, $index, $type, $descr, $divisor, '1', 11.00, 11.5, 14.5, 15, $voltage);
        }
    }
}
