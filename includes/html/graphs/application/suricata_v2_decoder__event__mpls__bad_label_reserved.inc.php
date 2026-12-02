<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'MPLS pkts/s';
$descr = 'Bad Lbl Res';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__mpls__bad_label_reserved']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__mpls__bad_label_reserved']);
}

require 'includes/html/graphs/generic_stats.inc.php';
