<?php

use LibreNMS\RRD\RrdNaming;

$name = 'php-fpm';
$ds = 'data';

if (isset($vars['phpfpm_pool'])) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'pools___' . $vars['phpfpm_pool'] . '___' . $stat]);
} else {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'totals___' . $stat]);
}
