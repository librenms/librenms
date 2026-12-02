<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'panos-panFlowDosBlkNumEntries');

$ds = 'panFlowDosBlkNumEntries';

$colour_area = '9999cc';
$colour_line = '0000cc';

$colour_area_max = '9999cc';

$graph_max = 1;

$unit_text = 'Entries';

require 'includes/html/graphs/generic_simplex.inc.php';
