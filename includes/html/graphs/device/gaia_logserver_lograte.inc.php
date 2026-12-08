<?php

use LibreNMS\RRD\RrdNaming;

require 'includes/html/graphs/common.inc.php';

$rrd_filename = RrdNaming::name($device['hostname'], 'gaia_logserver_lograte');
$graph_params->vertical_label = 'Logs per second';

$rrd_options[] = "DEF:lograte=$rrd_filename:LogReceiveRate:LAST";

$rrd_options[] = 'LINE1.5:lograte#cc0000:' . RrdNaming::safeDescr('Log Rate');
$rrd_options[] = "GPRINT:lograte:LAST:Current\:%4.0lf";
$rrd_options[] = "GPRINT:lograte:AVERAGE:Average\:%4.0lf";
$rrd_options[] = "GPRINT:lograte:MAX:Max\:%4.0lf\l";
