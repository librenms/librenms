<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'sap-' . $vars['traffic_id']);

$stats = [
    'sapIngressBits' => 'Ingress Bits',
    'sapEgressBits' => 'Egress Bits',
    'sapIngressDroppedBi' => 'Ingress Drops Bits',
    'sapEgressDroppedBit' => 'Egress Drops Bits',
];

foreach ($stats as $stat => $descr) {
    $i++;
    $rrd_list[$i]['filename'] = $rrd_filename;
    $rrd_list[$i]['descr'] = $descr;
    $rrd_list[$i]['ds'] = $stat;
    if (str_contains($stat, 'Out') || str_contains($stat, 'Retrans') || str_contains($stat, 'Attempt')) {
        $rrd_list[$i]['invert'] = true;
    }
}

$colours = 'mixed';

$unit_text = 'SAP Traffic';

require 'includes/html/graphs/generic_multi_line.inc.php';
