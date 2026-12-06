<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'GRE pkts/s';
$descr = 'Ver1 No Key';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__gre__version1_no_key']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__gre__version1_no_key']);
}

require 'includes/html/graphs/generic_stats.inc.php';
