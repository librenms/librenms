<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub';
$unit_text = 'Submissions';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
