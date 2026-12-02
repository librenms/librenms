<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'ICMPv4 pkts/s';
$descr = 'Unknown Ver';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__icmpv4__ipv4_unknown_ver']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__icmpv4__ipv4_unknown_ver']);
}

require 'includes/html/graphs/generic_stats.inc.php';
