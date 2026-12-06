<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'Geneve packets/s';
$descr = 'Unknown Payload';
$descr_len = 20;
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__geneve__unknown_payload_type']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__geneve__unknown_payload_type']);
}

require 'includes/html/graphs/generic_stats.inc.php';
