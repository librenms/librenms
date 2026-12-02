<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'flows/s';
$descr = 'TLS';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___app_layer__flow__tls']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___app_layer__flow__tls']);
}

require 'includes/html/graphs/generic_stats.inc.php';
