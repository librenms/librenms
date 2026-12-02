<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub_2xx';
$unit_text = 'HTML Status';
$descr = '2xx';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
