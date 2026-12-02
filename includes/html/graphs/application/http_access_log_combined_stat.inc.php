<?php

use LibreNMS\RRD\RrdNaming;

$name = 'http_access_log_combined';
$colours = 'psychedelic';
$dostack = 0;
$printtotal = 0;
$addarea = 1;
$transparency = 15;
$scale_min = 0;

$logs = $app->data['logs'];

$descr_len = 12;

if (! isset($vars['log_stat'])) {
    d_echo('$vars["log_stat"] undef');

    return;
}
if (in_array($vars['log_stat'], ['bytes', 'bytes_max', 'bytes_mean', 'bytes_median', 'bytes_min', 'bytes_mode', 'bytes_range', 'size', 'error_size'])) {
    $unit_text = $vars['log_stat'] . ' Bytes';
}
else {
    $unit_text = $vars['log_stat'] . ' Count';
}

$rrd_list = [];
foreach ($logs as $log) {
    $rrd_filename = RrdNaming::name($device['hostname'], ['app', $name, $app->app_id, 'logs___' . $log . '___' . $vars['log_stat']]);

    if (Rrd::checkRrdExists($rrd_filename)) {
        $log_len = strlen((string) $log);
        if ($descr_len < $log_len) {
            $descr_len = $log_len;
        }

        $rrd_list[] = [
            'filename' => $rrd_filename,
            'descr' => $log,
            'ds' => 'data',
        ];
    }
}

require 'includes/html/graphs/generic_multi_line.inc.php';
