<?php

use LibreNMS\RRD\RrdNaming;

$name = 'mojo_cape_submit';
$unit_text = 'App Protos';
$colours = 'psychedelic';
$descr = 'App Protos';
$ds = 'app_protos';

if (isset($vars['slug'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'slugs___-___' . $vars['slug']]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);
}

require 'includes/html/graphs/generic_stats.inc.php';
