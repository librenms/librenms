<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'resp_500';
$descr = 'resp_500';
$ds = 'resp_500';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
