<?php

use LibreNMS\RRD\RrdNaming;

$ds = 'sub_size';
$unit_text = 'Bytes';
$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'suricata_extract', $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
