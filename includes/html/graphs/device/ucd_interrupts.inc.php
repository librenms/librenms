<?php

use LibreNMS\RRD\RrdNaming;

$filename = RrdNaming::name($device['hostname'], 'ucd_ssRawInterrupts');

$ds = 'value';

$unit_text = 'Interrupts/s';

$float_precision = 3;

$descr = '';

require 'includes/html/graphs/generic_stats.inc.php';
