<?php

use LibreNMS\RRD\RrdNaming;

$name = 'cape';
$app_id = $app['app_id'];
$unit_text = 'Crash Issues Per Run';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 1;
$addarea = 0;
$transparency = 15;
$float_precision = 3;

$vars['stddev'] = ($vars['stddev'] ?? 'off') === 'on' ? 'on' : 'off';

if (isset($vars['package'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app['app_id'], 'pkg-crash_issues___-___', $vars['package']]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app['app_id'], 'crash_issues']);
}

$descr = 'Average';
$ds = 's3crash_issues';

require 'includes/html/graphs/generic_stats.inc.php';
