<?php

declare(strict_types=1);

$unit_text = 'secs/sec';

$stats_list = [
    'cpu-time' => [
        'stat' => 'cpu-time',
        'descr' => 'CPU',
    ],
    'system-time' => [
        'stat' => 'system-time',
        'descr' => 'System',
    ],
    'user-time' => [
        'stat' => 'user-time',
        'descr' => 'User',
    ],
];

require 'oslv_monitor-common.inc.php';
