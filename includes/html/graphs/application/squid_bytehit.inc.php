<?php

use LibreNMS\RRD\RrdNaming;

$name = 'squid';
$colours = 'mixed';
$unit_text = 'byte hit ratio';
$unitlen = 15;
$bigdescrlen = 15;
$smalldescrlen = 15;
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => '1 minute',
        'ds' => 'reqbyteratio1',
        'colour' => '582a72',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => '5 minute',
        'ds' => 'reqbyteratio5',
        'colour' => '28774f',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => '60 minute',
        'ds' => 'reqbyteratio60',
        'colour' => '28536c',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
