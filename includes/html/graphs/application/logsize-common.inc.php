<?php

use LibreNMS\RRD\RrdNaming;

$name = 'logsize';

if (isset($vars['log_set']) && isset($vars['log_file'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['log_set'] . '_____-_____' . $vars['log_file']]);
} elseif (isset($vars['log_set'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, $vars['log_set']]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id]);
}
