<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = '% Of Packets';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['sinstance']]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);
}

$rrd_list = [
    [
        'filename' => $rrd_filename,
        'descr' => 'Dropped',
        'ds' => 'drop_percent',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'If Dropped',
        'ds' => 'ifdrop_percent',
    ],
    [
        'filename' => $rrd_filename,
        'descr' => 'Error',
        'ds' => 'error_percent',
    ],
];

require 'includes/html/graphs/generic_multi_line.inc.php';
