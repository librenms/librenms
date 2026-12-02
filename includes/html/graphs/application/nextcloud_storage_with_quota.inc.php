<?php

use LibreNMS\RRD\RrdNaming;

$name = 'nextcloud';
$unit_text = 'bytes';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'free']);
$used_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'used']);
$total_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'total']);
$quota_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'quota']);

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'free',
        'ds' => 'data',
    ],
    [
        'filename' => $used_rrd_filename,
        'descr' => 'used',
        'ds' => 'data',
    ],
    [
        'filename' => $total_rrd_filename,
        'descr' => 'total',
        'ds' => 'data',
    ],
    [
        'filename' => $quota_rrd_filename,
        'descr' => 'quota',
        'ds' => 'data',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
