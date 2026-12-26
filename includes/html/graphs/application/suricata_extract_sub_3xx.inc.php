<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub_3xx';
$unit_text = 'HTML Status';
$descr = '3xx';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
