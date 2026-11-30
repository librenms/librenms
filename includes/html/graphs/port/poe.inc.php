<?php

$oids = [
    'PortConsumption' => __('port.poe.consumption'),
    'PortPwrAvailable' => __('port.poe.available'),
    'PortPwrAllocated' => __('port.poe.allocated'),
    'PortMaxPwrDrawn' => __('port.poe.peak'),
];

$i = 0;
$rrd_filename = get_port_rrdfile_path($device['hostname'], $port['port_id'], 'poe');

if (Rrd::checkRrdExists($rrd_filename)) {
    foreach ($oids as $oid => $label) {
        $rrd_list[$i]['filename'] = $rrd_filename;
        $rrd_list[$i]['descr'] = $label;
        $rrd_list[$i]['ds'] = $oid;
        $i++;
    }
}

$colours = 'mixed';
$nototal = 1;
$unit_text = 'W';
$divider = 1000;
$scale_min = 0;

require 'includes/html/graphs/generic_v3_multiline_float.inc.php';
