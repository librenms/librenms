<?php

use LibreNMS\RRD\RrdNaming;

$rrd = RrdNaming::name($device['hostname'], ['app', 'memcached', $app->app_id]);
if (Rrd::checkRrdExists($rrd)) {
    $rrd_filename = $rrd;
}
