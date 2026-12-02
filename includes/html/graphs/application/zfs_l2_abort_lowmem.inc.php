<?php

use LibreNMS\RRD\RrdNaming;

$name = 'zfs';
$unit_text = 'Instances/Second';
$colours = 'psychedelic';
$descr = 'L2 Abort Lowmem';
$ds = 'l2_abort_lowmem';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, '_____group2']);

require 'includes/html/graphs/generic_stats.inc.php';
