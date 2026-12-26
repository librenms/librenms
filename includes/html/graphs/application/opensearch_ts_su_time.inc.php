<?php

use LibreNMS\RRD\RrdNaming;

$name = 'opensearch';
$unit_text = 'Millisec/Sec';
$colours = 'greens';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'ts']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Suggest Time',
        'ds' => 'ts_su_time',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
