<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'req_options';
$descr = 'req_options';
$ds = 'req_options';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
