<?php

use LibreNMS\RRD\RrdNaming;

require 'includes/html/graphs/common.inc.php';

$rrd_filename = RrdNaming::name($device['hostname'], 'gaia_firewall_lograte');
$graph_params->vertical_label = 'Logs per second';

$rrd_options[] = "DEF:fw_lograte=$rrd_filename:fwlograte:LAST";

$rrd_options[] = 'LINE1.5:fw_lograte#cc0000:' . RrdNaming::safeDescr('Log Rate');
$rrd_options[] = "GPRINT:fw_lograte:LAST:Current\:%4.0lf";
$rrd_options[] = "GPRINT:fw_lograte:AVERAGE:Average\:%4.0lf";
$rrd_options[] = "GPRINT:fw_lograte:MAX:Max\:%4.0lf\l";
