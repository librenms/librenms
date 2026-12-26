<?php

use LibreNMS\RRD\RrdNaming;

$name = 'squid';
$colours = 'mixed';
$unit_text = 'per second';
$unitlen = 10;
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
        'descr' => 'requests',
        'ds' => 'serverrequests',
        'colour' => '582a72',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'hits',
        'ds' => 'servererrors',
        'colour' => '28774f',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
