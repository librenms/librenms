<?php

use LibreNMS\RRD\RrdNaming;

$rrd_filename = RrdNaming::name($device['hostname'], 'cipsec_flow');

$ds_in = 'InOctets';
$ds_out = 'OutOctets';

require 'includes/html/graphs/generic_data.inc.php';
