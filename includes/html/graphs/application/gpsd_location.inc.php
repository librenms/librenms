<?php

use LibreNMS\RRD\RrdNaming;

require 'includes/html/graphs/common.inc.php';

$scale_min = -180;
$scale_max = 180;
$colours = 'rainbow';
$nototal = 1;

$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'gpsd', $app->app_id, 'location']);
$array = [
    'latitude' => ['descr' => 'Latitude'],
    'longitude' => ['descr' => 'Longitude'],
];

$i = 0;

if (Rrd::checkRrdExists($rrd_filename)) {
    foreach ($array as $ds => $var) {
        $rrd_list[$i]['filename'] = $rrd_filename;
        $rrd_list[$i]['descr'] = $var['descr'];
        $rrd_list[$i]['ds'] = $ds;
        $rrd_list[$i]['colour'] = App\Facades\LibrenmsConfig::get("graph_colours.$colours" . ($i + 2));
        $i++;
    }
} else {
    throw new LibreNMS\Exceptions\RrdGraphException("No Data file $rrd_filename");
}

require 'includes/html/graphs/generic_multi_line.inc.php';
