<?php

use LibreNMS\RRD\RrdNaming;

require 'includes/html/graphs/common.inc.php';

$rrdfilename = RrdNaming::name($device['hostname'], 'ubnt-airfiber-mib');

if (Rrd::checkRrdExists($rrdfilename)) {
    $rrd_options[] = 'COMMENT:Octets                 Now      Min     Max\\n';
    $rrd_options[] = 'DEF:rxoctetsAll=' . $rrdfilename . ':rxoctetsAll:AVERAGE';
    $rrd_options[] = 'LINE1:rxoctetsAll#00CC00:Rx Octets      ';
    $rrd_options[] = 'GPRINT:rxoctetsAll:LAST:%0.2lf%s';
    $rrd_options[] = 'GPRINT:rxoctetsAll:MIN:%0.2lf%s';
    $rrd_options[] = 'GPRINT:rxoctetsAll:MAX:%0.2lf%s\\\l';
}
