<?php

declare(strict_types=1);

/*
 * LibreNMS
 *
 * Copyright (c) 2017 Søren Friis Rosiak <sorenrosiak@gmail.com>
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use LibreNMS\Enum\SensorType;

$temp = snmpwalk_cache_multi_oid($device, 'trpzSysPowerSupplyTable', [], 'TRAPEZE-NETWORKS-SYSTEM-MIB');
$cur_oid = '.1.3.6.1.4.1.14525.4.8.1.1.13.1.2.1.2.';

if (is_array($temp)) {
    //Create State Index
    $state_name = 'trpzSysPowerSupplyStatus';
    $states = [
        ['value' => 1, 'generic' => 1, 'descr' => 'other'],
        ['value' => 2, 'generic' => 3, 'descr' => 'unknown'],
        ['value' => 3, 'generic' => 2, 'descr' => 'ac-failed'],
        ['value' => 4, 'generic' => 2, 'descr' => 'dc-failed'],
        ['value' => 5, 'generic' => 0, 'descr' => 'ac-ok-dc-ok'],
    ];
    create_state_index($state_name, $states);

    foreach ($temp as $index => $entry) {
        $descr = $temp[$index]['trpzSysPowerSupplyDescr'];
        //Discover Sensors
        discover_sensor(null, SensorType::State, $device, $cur_oid . $index, $index, $state_name, $descr, 1, 1, null, null, null, null, $temp[$index]['trpzSysPowerSupplyStatus'], 'snmp', $index);
    }
}
