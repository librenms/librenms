<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'flows/s';
$descr = 'NTP';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___app_layer__flow__ntp']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___app_layer__flow__ntp']);
}

require 'includes/html/graphs/generic_stats.inc.php';
