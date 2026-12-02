<?php

use LibreNMS\RRD\RrdNaming;

$name = 'zfs';
$unit_text = 'ops';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____asyncq_write_a']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Active',
        'ds' => 'data',
    ],
    [
        'filename' => RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['pool'] . '____asyncq_write_p']),
        'descr' => 'Pending',
        'ds' => 'data',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
