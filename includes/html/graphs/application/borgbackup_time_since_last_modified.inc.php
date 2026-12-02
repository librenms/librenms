<?php

use LibreNMS\RRD\RrdNaming;

$name = 'borgbackup';
$unit_text = 'Seconds';
$descr = 'Since Mtime';
$ds = 'data';
$no_hourly = true;

$name_part = 'time_since_last_modified';

if (isset($vars['borgrepo'])) {
    $name_part = 'repos___' . $vars['borgrepo'] . '___' . $name_part;
} else {
    $name_part = 'totals___' . $name_part;
}

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $name_part]);

require 'includes/html/graphs/generic_stats.inc.php';
