<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'events/sec';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 1;
$addarea = 0;
$transparency = 15;

if (isset($vars['sinstance'])) {
    $tcp__overlap_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___tcp__overlap']);
} else {
    $tcp__overlap_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___tcp__overlap']);
}

$rrd_list = [];
if (Rrd::checkRrdExists($tcp__overlap_rrd_filename)) {
    $rrd_list[] = [
        'filename' => $tcp__overlap_rrd_filename,
        'descr' => 'TCP Overlap',
        'ds' => 'data',
    ];
} else {
    d_echo('RRD "' . $tcp__overlap_rrd_filename . '" not found');
}

require 'includes/html/graphs/generic_multi_line.inc.php';
