<?php

use LibreNMS\RRD\RrdNaming;

$name = 'zfs';
$unit_text = 'bandwidth';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____bandwidth_r']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Read',
        'ds' => 'data',
    ],
    [
        'filename' => RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____bandwidth_w']),
        'descr' => 'Write',
        'ds' => 'data',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
