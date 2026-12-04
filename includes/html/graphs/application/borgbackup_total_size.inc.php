<?php

use LibreNMS\RRD\RrdNaming;

$name = 'borgbackup';
$unit_text = 'Bytes';
$descr = 'Orig Size';
$ds = 'data';
$no_hourly = true;

$name_part = 'total_size';

if (isset($vars['borgrepo'])) {
    $name_part = 'repos___' . $vars['borgrepo'] . '___' . $name_part;
} else {
    $name_part = 'totals___' . $name_part;
}

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $name_part]);

require 'includes/html/graphs/generic_stats.inc.php';
