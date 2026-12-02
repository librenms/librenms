<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'sgos_server_connections_active');

require 'includes/html/graphs/common.inc.php';

$ds = 'server_conn_active';

$colour_area = '9999cc';
$colour_line = 'ff0000';

$colour_area_max = '9999cc';

$scale_min = '0';

$unit_text = 'Active Conn';

require 'includes/html/graphs/generic_simplex.inc.php';
