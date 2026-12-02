<?php

use LibreNMS\RRD\RrdNaming;

$name = 'zfs';
$unit_text = 'ms';
$divider = 1000000;
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____asyncq_wait_w']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Write',
        'ds' => 'data',
    ],
    [
        'filename' => RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____asyncq_wait_r']),
        'descr' => 'Read',
        'ds' => 'data',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
