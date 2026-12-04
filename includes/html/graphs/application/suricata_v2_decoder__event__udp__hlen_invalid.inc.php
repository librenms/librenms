<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'UDP pkts/s';
$descr = 'Hlen Invalid';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__udp__hlen_invalid']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__udp__hlen_invalid']);
}

require 'includes/html/graphs/generic_stats.inc.php';
