<?php

use LibreNMS\RRD\RrdNaming;

$name = 'opensearch';
$unit_text = 'Nodes';
$colours = 'greens';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'c']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Data Nodes',
        'ds' => 'c_data_nodes',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
