<?php

use App\Facades\Rrd;
use App\Models\Sensor;
use Illuminate\Support\Facades\Gate;

if (is_numeric($vars['id'])) {
    $sensor = Sensor::find($vars['id']);

    if ($sensor && ($auth || device_permitted($sensor->device_id) || Gate::allows('view', $sensor))) {
        $device = device_by_id_cache($sensor->device_id);

        $rrd_filename = Rrd::name($device['hostname'], get_sensor_rrd_name($device, $sensor));

        $title = ' :: Sensor :: ' . $sensor->sensor_descr;
        $auth = true;
    }
}
