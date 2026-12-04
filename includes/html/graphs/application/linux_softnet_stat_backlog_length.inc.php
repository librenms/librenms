<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'backlog_length';
$unit_text = 'Backlog Length';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'linux_softnet_stat', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
