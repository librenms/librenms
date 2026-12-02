<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'IPv4 pkts/s';
$descr = 'Frag Ignored';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ipv4__frag_ignored']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ipv4__frag_ignored']);
}

require 'includes/html/graphs/generic_stats.inc.php';
