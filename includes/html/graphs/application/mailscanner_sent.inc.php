<?php

use LibreNMS\RRD\RrdNaming;

$nototal = 1;

$ds_in = 'msg_recv';
$ds_out = 'msg_sent';

$graph_titel .= '::messages';
$unit_text = 'Messages/sec';

$colour_line_in = '008800FF';
$colour_line_out = '000088FF';
$colour_area_in = 'CEFFCE66';
$colour_area_out = 'CECEFF66';
$colour_area_in_max = 'CC88CC';
$colour_area_out_max = 'FFEFAA';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'mailscannerV2', $app->app_id]);

require 'includes/html/graphs/generic_duplex.inc.php';
