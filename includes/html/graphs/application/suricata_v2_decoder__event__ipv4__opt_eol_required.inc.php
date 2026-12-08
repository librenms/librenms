<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'IPv4 pkts/s';
$descr = 'Opt EOL Req';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ipv4__opt_eol_required']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ipv4__opt_eol_required']);
}

require 'includes/html/graphs/generic_stats.inc.php';
