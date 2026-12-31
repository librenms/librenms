<?php

/*
 * LibreNMS module to display F5 LTM Virtual Server Details
 *
 * Copyright (c) 2016 Aaron Daniels <aaron@daniels.id.au>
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

$rrd_options[] = 'COMMENT:LTM Pool Members                               Now      Avg      Max\\n';
$colours = array_merge(App\Facades\LibrenmsConfig::get('graph_colours.mixed'), App\Facades\LibrenmsConfig::get('graph_colours.manycolours'), App\Facades\LibrenmsConfig::get('graph_colours.manycolours'));
$count = 0;
d_echo('<pre>');

// Is the ID we are looking for a valid LTM VS Pool
foreach ($members as $member) {
    $label = $member->name;
    $rrd_filename = Rrd::name($device['hostname'], ['f5-ltm-poolmember', (string) ($member->pool ?: $member->name), $member->hash()]);
        if (Rrd::checkRrdExists($rrd_filename)) {
            d_echo("\n  Adding PM: " . $label . "\t+ added to the graph");

            // Grab a colour from the array.
            if (isset($colours[$count])) {
                $colour = $colours[$count];
            } else {
                d_echo("\nError: Out of colours. Have: " . (count($colours) - 1) . ', Requesting:' . $count);
            }

            $rrd_options[] = 'DEF:DS' . $count . '=' . $rrd_filename . ':bytesout:AVERAGE';
            $rrd_options[] = 'CDEF:MOD' . $count . '=DS' . $count . ',8,*';
            $rrd_options[] = 'LINE1.25:MOD' . $count . '#' . $colour . ':' . str_pad(substr((string) $label, 0, 40), 40);
            $rrd_options[] = 'GPRINT:MOD' . $count . ':LAST:%6.2lf%s';
            $rrd_options[] = 'GPRINT:MOD' . $count . ':AVERAGE:%6.2lf%s';
            $rrd_options[] = 'GPRINT:MOD' . $count . ":MAX:%6.2lf%s\l";
            $count++;
        }
    } // End Foreach
d_echo('</pre>');
