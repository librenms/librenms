<?php

use LibreNMS\RRD\RrdNaming;

$name = 'squid';
$colours = 'mixed';
$unit_text = 'file descr.';
$unitlen = 11;
$bigdescrlen = 11;
$smalldescrlen = 11;
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'in use',
        'ds' => 'curfiledescrcnt',
        'colour' => '28536c',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'max',
        'ds' => 'curfiledescrmax',
        'colour' => 'd46a6a',
    ],
];

require 'includes/html/graphs/generic_v3_multiline.inc.php';
