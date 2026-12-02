<?php

use LibreNMS\RRD\RrdNaming;

$name = 'zfs';
$unit_text = 'Bytes';
$colours = 'psychedelic';
$descr = 'L2 Log Blk Asize';
$ds = 'l2_log_blk_asize';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, '_____group2']);

require 'includes/html/graphs/generic_stats.inc.php';
