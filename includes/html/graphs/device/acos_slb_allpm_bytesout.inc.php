<?php

/*
 * LibreNMS module to display A10 ACOS SLB Service Group Member details
 *
 * Graphs all Service Group Members belonging to the Service Group ($vars['id']).
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use App\Models\Loadbalancer;
use LibreNMS\Enum\LoadBalancerType;

$pool = Loadbalancer::where('device_id', $device['device_id'])
    ->where('type', LoadBalancerType::Pool)
    ->find($vars['id'] ?? 0);
$members = $pool ? Loadbalancer::where('device_id', $device['device_id'])
    ->where('type', LoadBalancerType::PoolMember)
    ->where('pool', $pool->name)
    ->where('disabled', false)
    ->orderBy('name')
    ->get() : collect();

include 'includes/html/graphs/common.inc.php';
$graph_params->scale_min = 0;

$rrd_options[] = 'COMMENT:ACOS SLB Pool Members          Now      Avg      Max\\n';
$colours = array_merge(App\Facades\LibrenmsConfig::get('graph_colours.mixed'), App\Facades\LibrenmsConfig::get('graph_colours.manycolours'), App\Facades\LibrenmsConfig::get('graph_colours.manycolours'));
$count = 0;

foreach ($members as $member) {
    $label = "{$member->name}:{$member->port}";
    $rrd_filename = Rrd::name($device['hostname'], ['acos-slb-member', $label, $member->hash()]);
        if (Rrd::checkRrdExists($rrd_filename)) {
            $colour = $colours[$count] ?? $colours[0];

            $rrd_options[] = 'DEF:DS' . $count . '=' . $rrd_filename . ':bytesout:AVERAGE';
            $rrd_options[] = 'LINE1.25:DS' . $count . '#' . $colour . ':' . str_pad(substr(str_replace(':', '\:', (string) $label), 0, 40), 40);
            $rrd_options[] = 'GPRINT:DS' . $count . ':LAST:%6.2lf%s';
            $rrd_options[] = 'GPRINT:DS' . $count . ':AVERAGE:%6.2lf%s';
            $rrd_options[] = 'GPRINT:DS' . $count . ":MAX:%6.2lf%s\l";
            $count++;
        }
}
