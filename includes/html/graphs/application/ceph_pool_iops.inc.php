<?php

use LibreNMS\RRD\RrdNaming;

$scale_min = 0;

require 'includes/html/graphs/common.inc.php';

$rrd_filename = RrdNaming::name($device['hostname'], ['app', 'ceph', $app->app_id, 'pool', $vars['pool']]);

$ds = 'ops';

$colour_area = 'EEEEEE';
$colour_line = '36393D';

$colour_area_max = 'FFEE99';

$graph_max = 1;

$unit_text = 'Operations';

require 'includes/html/graphs/generic_simplex.inc.php';
