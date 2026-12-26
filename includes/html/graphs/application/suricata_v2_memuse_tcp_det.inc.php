<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'bytes';
$ds = 'data';
$descr = 'TCP Memuse';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___tcp__memuse']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___tcp__memuse']);
}

require 'includes/html/graphs/generic_stats.inc.php';
