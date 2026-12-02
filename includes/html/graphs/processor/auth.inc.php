<?php

use LibreNMS\RRD\RrdNaming;

$proc = dbFetchRow('SELECT * FROM `processors` where `processor_id` = ?', [$vars['id']]);

if (is_numeric($proc['device_id']) && ($auth || device_permitted($proc['device_id']))) {
    $device = device_by_id_cache($proc['device_id']);
    $rrd_filename = RrdNaming::name($device['hostname'], ['processor', $proc['processor_type'], $proc['processor_index']]);
    $title = ' :: Processor :: ' . $proc['processor_descr'];
    $auth = true;
}
