<?php

use App\Models\Sensor;
use LibreNMS\RRD\RrdNaming;

if (is_numeric($vars['id'])) {
    $sensor = Sensor::find($vars['id']);

    if ($auth || device_permitted($sensor->device_id)) {
        $device = device_by_id_cache($sensor->device_id);

        $rrd_filename = RrdNaming::name($device['hostname'], get_sensor_rrd_name($device, $sensor));

        $title = ' :: Sensor :: ' . $sensor->sensor_descr;
        $auth = true;
    }
}
