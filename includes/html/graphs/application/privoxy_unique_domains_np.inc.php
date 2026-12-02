<?php

use LibreNMS\RRD\RrdNaming;

$unit_text = 'unique_domains_np';
$descr = 'unique_domains_np';
$ds = 'unique_domains_np';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', $app->app_type, $app->app_id]);

require 'includes/html/graphs/generic_stats.inc.php';
