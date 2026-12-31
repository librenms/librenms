<?php

/*
 * LibreNMS module to display F5 LTM Virtual Server Details
 *
 * Copyright (c) 2021 Martin Bergström <martin@bergstr0m.se>
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

use App\Models\Loadbalancer;
use LibreNMS\Enum\LoadBalancerType;

$lb = Loadbalancer::where('device_id', $device['device_id'])
    ->where('type', LoadBalancerType::VirtualServer)
    ->find($vars['id'] ?? 0);

if ($lb !== null) {
    $label = $lb->name;
    $hash = $lb->hash();

    $rrd_filename = Rrd::name($device['hostname'], ['f5-ltm-vs', $label, $hash, 'currconns']);
    if (Rrd::checkRrdExists($rrd_filename)) {
        require 'includes/html/graphs/common.inc.php';
        $ds = 'currconns';

        $colour_area = '9999cc';
        $colour_line = '0000cc';

        $colour_area_max = '9999cc';

        $graph_max = 1;

        $unit_text = 'Current Connections';
        $line_text = 'Current Connections';
        require 'includes/html/graphs/generic_simplex.inc.php';
    }
}
