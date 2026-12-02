<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub_4xx';
$unit_text = 'HTML Status';
$descr = '4xx';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
