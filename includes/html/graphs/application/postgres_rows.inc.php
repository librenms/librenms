<?php

use LibreNMS\RRD\RrdNaming;

$name = 'postgres';
$scale_min = 0;
$colours = 'mixed';
$unit_text = 'Rows/Sec';
$unitlen = 10;
$bigdescrlen = 15;
$smalldescrlen = 15;
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

if (isset($vars['database'])) {
    $rrd_name_array = ['app', $name, $app->app_id, $vars['database']];
} else {
    $rrd_name_array = ['app', $name, $app->app_id];
}

$rrd_filename = RrdNaming::name($device['hostname'], $rrd_name_array);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Returned',
        'ds' => 'ret',
        'colour' => '582A72',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'Fetched',
        'ds' => 'fetch',
        'colour' => 'AA6C39',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'Inserted',
        'ds' => 'ins',
        'colour' => 'FFD1AA',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'Updated',
        'ds' => 'upd',
        'colour' => '88CC88',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'Deleted',
        'ds' => 'del',
        'colour' => '28536C',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
