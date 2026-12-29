<?php

declare(strict_types=1);

use LibreNMS\Enum\SensorType;

$aos6_temp_oids = snmpwalk_cache_multi_oid($device, 'chasChassisEntry', [], 'ALCATEL-IND1-CHASSIS-MIB', 'nokia/aos6', '-OQUse');

foreach ($aos6_temp_oids as $index => $entry) {
    if (is_numeric($entry['chasHardwareBoardTemp']) && $entry['chasHardwareBoardTemp'] != 0) {
        $oid = '.1.3.6.1.4.1.6486.800.1.1.1.3.1.1.3.1.4.' . $index;
        $value = $entry['chasHardwareBoardTemp'];
        $limit = $entry['chasDangerTempThreshold'];
        $warn_limit = $entry['chasTempThreshold'];
        $limit_low = '0'; //from documentation
        $warn_limit_low = '5';
        $descr = 'Chassis-' . ($index - 568) . ' Temperature';

        discover_sensor(null, SensorType::Temperature, $device, $oid, $index, 'aos6', $descr, 1, 1, $limit_low, $warn_limit_low, $warn_limit, $limit, $value, 'snmp');
    }
}
