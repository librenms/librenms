<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'IPv4 pkts/s';
$descr = 'Opt Invalid Len';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ipv4__opt_invalid_len']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ipv4__opt_invalid_len']);
}

require 'includes/html/graphs/generic_stats.inc.php';
