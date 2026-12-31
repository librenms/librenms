<?php

declare(strict_types=1);

/*
 * LibreNMS module to display Cisco Class-Based QoS Details
 *
 * Copyright (c) 2015 Aaron Daniels <aaron@daniels.id.au>
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

$cbqos_parameter_name = 'bufferdrops';
$cbqos_operator = '*';
$cbqos_operator_param = '1';
include 'includes/html/graphs/port/qos_cisco_cbqos_generic.inc.php';
