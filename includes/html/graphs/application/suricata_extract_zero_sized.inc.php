<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'zero_sized';
$unit_text = 'Files';
$descr = 'Zero Sized';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
