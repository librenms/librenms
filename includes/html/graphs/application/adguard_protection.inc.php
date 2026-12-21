<?php

require 'includes/html/graphs/common.inc.php';

$graph_params->scale_min = 0;
$graph_params->scale_max = 1;

$colours = 'mixed';
$nototal = (($width < 224) ? 1 : 0);
$descr_len = 19;
$unit_text = 'State';
$rrd_filename = Rrd::name($device['hostname'], ['app', 'adguard', $app->app_id]);
$array = [
    'running' => ['descr' => 'Running'],
    'protection' => ['descr' => 'Protection enabled'],
];

$i = 0;
$rrd_list = [];
foreach ($array as $ds => $var) {
    $rrd_list[$i]['filename'] = $rrd_filename;
    $rrd_list[$i]['descr'] = $var['descr'];
    $rrd_list[$i]['ds'] = $ds;
    $rrd_list[$i]['colour'] = App\Facades\LibrenmsConfig::get("graph_colours.$colours.$i");
    $i++;
}

require 'includes/html/graphs/generic_multi_line.inc.php';
