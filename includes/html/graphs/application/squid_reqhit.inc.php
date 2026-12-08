<?php

use LibreNMS\RRD\RrdNaming;

$name = 'squid';
$colours = 'mixed';
$unit_text = 'hit ratio';
$unitlen = 9;
$bigdescrlen = 9;
$smalldescrlen = 9;
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => '1 minute',
        'ds' => 'reqhitratio1',
        'colour' => '582a72',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => '5 minute',
        'ds' => 'reqhitratio5',
        'colour' => '28774f',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => '60 minute',
        'ds' => 'reqhitratio60',
        'colour' => '28536c',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
