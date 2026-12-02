<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub_fail';
$unit_text = 'Sub Fails';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
