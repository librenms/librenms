<?php

use LibreNMS\RRD\RrdNaming;

$name = 'hv-monitor';
$unit_text = 'Snapshots';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 0;
$transparency = 15;

if (isset($vars['vm'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'vm', $vars['vm']]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);
}
$descr = 'Snaps';
$ds = 'snaps';

require 'includes/html/graphs/generic_stats.inc.php';
