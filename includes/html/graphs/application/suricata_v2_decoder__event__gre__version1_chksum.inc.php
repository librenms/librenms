<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'GRE pkts/s';
$descr = 'Ver1 Chksum';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__gre__version1_chksum']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__gre__version1_chksum']);
}

require 'includes/html/graphs/generic_stats.inc.php';
