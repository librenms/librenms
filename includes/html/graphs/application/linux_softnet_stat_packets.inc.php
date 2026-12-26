<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'packets';
$unit_text = 'Pkts/Sec';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'linux_softnet_stat', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
