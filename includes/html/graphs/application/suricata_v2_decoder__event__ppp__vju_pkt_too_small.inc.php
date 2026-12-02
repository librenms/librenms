<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'PPP pkts/s';
$descr = 'Vju Pkt Too Small';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ppp__vju_pkt_too_small']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ppp__vju_pkt_too_small']);
}

require 'includes/html/graphs/generic_stats.inc.php';
