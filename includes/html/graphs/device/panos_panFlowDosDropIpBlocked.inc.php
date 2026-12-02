<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'panos-panFlowDosDropIpBlocked');

$ds = 'panFlowDosDropIpBlocked';

$colour_area = '9999cc';
$colour_line = '0000cc';

$colour_area_max = '9999cc';

$graph_max = 1;

$unit_text = 'Packets Dropped';

require 'includes/html/graphs/generic_simplex.inc.php';
