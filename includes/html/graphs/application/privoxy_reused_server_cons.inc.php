<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'reused_server_cons';
$descr = 'reused_server_cons';
$ds = 'reused_server_cons';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
