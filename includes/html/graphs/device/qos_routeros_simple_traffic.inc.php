<?php

use LibreNMS\RRD\RrdNaming;

$qos = \App\Models\Qos::find($vars['qos_id']);
$rrd_filename = RrdNaming::name($device['hostname'], ['routeros-simplequeue', $qos->rrd_id]);

$ds_in = 'bytesin';
$ds_out = 'bytesout';

$multiplier = 8;

require 'includes/html/graphs/generic_data.inc.php';
