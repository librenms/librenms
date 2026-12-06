<?php

use LibreNMS\RRD\RrdNaming;

require 'includes/html/graphs/common.inc.php';
$scale_min = 0;
$nototal = 1;
$unit_text = 'Connections';
$unitlen = 15;
$bigdescrlen = 20;
$smalldescrlen = 15;
$colours = 'mixed';

$array = [
    'download' => 'Download',
    'upload' => 'Upload',
    'idle' => 'Idle',
];

$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'pureftpd', $app->app_id, 'connections']);

$rrd_list = [];
$i = 0;
foreach ($array as $ds => $descr) {
    $rrd_list[$i]['filename'] = $rrd_filename;
    $rrd_list[$i]['descr'] = $descr;
    $rrd_list[$i]['ds'] = $ds;
    $i++;
}

require 'includes/html/graphs/generic_multi_line_exact_numbers.inc.php';
