<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'resp_2xx_other';
$descr = 'resp_2xx_other';
$ds = 'resp_2xx_other';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
