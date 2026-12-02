<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'drops/sec';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 1;
$addarea = 0;
$transparency = 15;
$descr_len = 18;

if (isset($vars['sinstance'])) {
    $tcp__segment_memcap_drop_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___tcp__segment_memcap_drop']);
    $tcp__ssn_memcap_drop_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___tcp__ssn_memcap_drop']);
} else {
    $tcp__segment_memcap_drop_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___tcp__segment_memcap_drop']);
    $tcp__ssn_memcap_drop_rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___tcp__ssn_memcap_drop']);
}

$rrd_list = [];
if (Rrd::checkRrdExists($tcp__segment_memcap_drop_rrd_filename)) {
    $rrd_list[] = [
        'filename' => $tcp__segment_memcap_drop_rrd_filename,
        'descr' => 'TCP Seg Memcap',
        'ds' => 'data',
    ];
} else {
    d_echo('RRD "' . $tcp__segment_memcap_drop_rrd_filename . '" not found');
}
if (Rrd::checkRrdExists($tcp__ssn_memcap_drop_rrd_filename)) {
    $rrd_list[] = [
        'filename' => $tcp__ssn_memcap_drop_rrd_filename,
        'descr' => 'TCP SSN Memcap',
        'ds' => 'data',
    ];
} else {
    d_echo('RRD "' . $tcp__ssn_memcap_drop_rrd_filename . '" not found');
}

require 'includes/html/graphs/generic_multi_line.inc.php';
