<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'req_delete';
$descr = 'req_delete';
$ds = 'req_delete';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
