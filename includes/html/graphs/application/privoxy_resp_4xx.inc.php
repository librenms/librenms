<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'resp_4xx';
$descr = 'resp_4xx';
$ds = 'resp_4xx';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
