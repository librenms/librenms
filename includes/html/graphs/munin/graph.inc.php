<?php

// Attempt to draw a graph out of DSes we've collected from Munin plugins.
// Reverse engineering ftw!

use LibreNMS\RRD\RrdNaming;

$scale_min = 0;

require 'includes/html/graphs/common.inc.php';

if ($width > '500') {
    $descr_len = 24;
} else {
    $descr_len = 14;
    $descr_len += round(($width - 230) / 8.2);
}

if ($width > '500') {
    $rrd_options[] = 'COMMENT:' . substr(str_pad((string) $mplug['mplug_vlabel'], $descr_len), 0, $descr_len) . "   Current   Average  Maximum\l";
    $rrd_options[] = "COMMENT:\l";
} else {
    $rrd_options[] = 'COMMENT:' . substr(str_pad((string) $mplug['mplug_vlabel'], $descr_len), 0, $descr_len) . "   Current   Average  Maximum\l";
}

$c_i = 0;
$dbq = dbFetchRows('SELECT * FROM `munin_plugins_ds` WHERE `mplug_id` = ?', [$mplug['mplug_id']]);
foreach ($dbq as $ds) {
    $ds_filename = RrdNaming::name($device['hostname'], 'munin/' . $mplug['mplug_type'] . '_' . $ds['ds_name']);
    $ds_name = $ds['ds_name'];

    $rrd_options[] = 'DEF:' . $ds['ds_name'] . '=' . $ds_filename . ':val:AVERAGE';

    if ($ds['ds_graph'] == 'yes') {
        if (empty($ds['colour'])) {
            $colour = \App\Facades\LibrenmsConfig::get("graph_colours.mixed.$c_i");

            if (! $colour) {
                $c_i = 0;
                $colour = \App\Facades\LibrenmsConfig::get("graph_colours.mixed.$c_i");
            }

            $c_i++;
        } else {
            $colour = $ds['colour'];
        }

        $descr = RrdNaming::fixedSafeDescr($ds['ds_label'], $descr_len);

        $rrd_options[] = $ds['ds_draw'] . ':' . $ds_name . '#' . $colour . ':' . $descr;
        $rrd_options[] = 'GPRINT:' . $ds_name . ':LAST:%6.2lf%s';
        $rrd_options[] = 'GPRINT:' . $ds_name . ':AVERAGE:%6.2lf%s';
        $rrd_options[] = 'GPRINT:' . $ds_name . ':MAX:%6.2lf%s\\n';
    }
}//end foreach
