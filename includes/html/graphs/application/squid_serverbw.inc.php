<?php

use LibreNMS\RRD\RrdNaming;

$name = 'squid';
$colours = 'mixed';
$unit_text = 'kB/s';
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
        'descr' => 'server in',
        'ds' => 'serverinkb',
        'colour' => 'd46a6a',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'server out',
        'ds' => 'serveroutkb',
        'colour' => '28774f',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
