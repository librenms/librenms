<?php

use LibreNMS\RRD\RrdNaming;

$name = 'suricata';
$unit_text = 'pkt/s';
$descr = 'IMAP';
$ds = 'data';

if (isset($vars['sinstance'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'instance_' . $vars['sinstance'] . '___app_layer__tx__imap']);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___app_layer__tx__imap']);
}

require 'includes/html/graphs/generic_stats.inc.php';
