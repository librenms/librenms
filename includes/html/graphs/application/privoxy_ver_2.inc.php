<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'ver_2';
$descr = 'ver_2';
$ds = 'ver_2';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
