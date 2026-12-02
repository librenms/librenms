<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename_in = RrdNaming::name($device['hostname'], 'ucd_ssIORawReceived');
$rrd_filename_out = RrdNaming::name($device['hostname'], 'ucd_ssIORawSent');
$ds_in = 'value';
$ds_out = 'value';

$multiplier = 512;

require 'includes/html/graphs/generic_data.inc.php';
