<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'frequency';
$unit_text = 'PPM';
$graph_params->vertical_label = 'PPM';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'ntp-server', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
