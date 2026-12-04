<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'netscaler-stats-tcp');

$ds_in = 'TotRxBytes';
$ds_out = 'TotTxBytes';

$multiplier = 8;

require 'includes/html/graphs/generic_data.inc.php';
