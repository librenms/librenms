<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'IPv6 pkts/s';
$descr = 'DSTopts Unknown Opt';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ipv6__dstopts_unknown_opt']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ipv6__dstopts_unknown_opt']);
}

require 'includes/html/graphs/generic_stats.inc.php';
