<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'LT Null pkts/s';
$descr = 'Unsupported Type';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ltnull__unsupported_type']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ltnull__unsupported_type']);
}

require 'includes/html/graphs/generic_stats.inc.php';
