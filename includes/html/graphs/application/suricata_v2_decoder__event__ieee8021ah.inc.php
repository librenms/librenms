<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = '802.1ah pkts/s';
$descr = 'Header To Small';
$descr_len = 20;
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___decoder__event__ieee8021ah__header_too_small']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___decoder__event__ieee8021ah__header_too_small']);
}

require 'includes/html/graphs/generic_stats.inc.php';
