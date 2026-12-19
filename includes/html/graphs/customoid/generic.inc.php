<?php

$rrd_filename = Rrd::name($device['hostname'], [$type, $subtype]);

require 'includes/html/graphs/common.inc.php';

$scale_min = 0;
$graph_max = 1;
$unit_text = str_replace(['\\', ':'], '', (string) ($vars['unit'] ?? '')); // unit is free text, rrdtool treats these as escapes and separators

$ds = 'oid_value';

if (App\Data\Graphing\GraphOptions::showsPercentiles()) {
    $showPercentile = $customoid->customoid_show_percentile
        ?? $device->customoids()->where('customoid_descr', $subtype)->value('customoid_show_percentile');
    if ($showPercentile) {
        $percentile = (int) App\Facades\LibrenmsConfig::get('percentile_value', 95);
    }
}

$colour_area = '9999cc';
$colour_line = '0000cc';

$colour_area_max = '9999cc';

require 'includes/html/graphs/generic_simplex.inc.php';
