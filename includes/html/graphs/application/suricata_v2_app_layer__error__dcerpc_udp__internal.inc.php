<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'errors/s';
$descr = 'DCE RPC UDP';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___app_layer__error__dcerpc_udp__internal']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___app_layer__error__dcerpc_udp__internal']);
}

require 'includes/html/graphs/generic_stats.inc.php';
