<?php

declare(strict_types=1);

/*
 * LibreNMS module to capture details from various Load Balancers
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 */

if ($device['os'] == 'f5') {
    if (file_exists(base_path('includes/polling/loadbalancers/f5-ltm.inc.php'))) {
        include base_path('includes/polling/loadbalancers/f5-ltm.inc.php');
    }
    if (file_exists(base_path('includes/polling/loadbalancers/f5-gtm.inc.php'))) {
        include base_path('includes/polling/loadbalancers/f5-gtm.inc.php');
    }
    if (file_exists(base_path('includes/polling/loadbalancers/f5-ltm-currconns.inc.php'))) {
        include base_path('includes/polling/loadbalancers/f5-ltm-currconns.inc.php');
    }
}

// A10 Networks ACOS / Thunder devices (Virtual Servers, Service Groups, Real Servers)
if ($device['os'] == 'acos') {
    if (file_exists(base_path('includes/polling/loadbalancers/a10-acos-slb.inc.php'))) {
        include base_path('includes/polling/loadbalancers/a10-acos-slb.inc.php');
    }
}
