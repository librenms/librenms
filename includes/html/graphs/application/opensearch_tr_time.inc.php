<?php

use LibreNMS\RRD\RrdNaming;

$name = 'opensearch';
$unit_text = 'Millisec/Sec';
$colours = 'greens';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'tr']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Index Time',
        'ds' => 'tr_time',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
