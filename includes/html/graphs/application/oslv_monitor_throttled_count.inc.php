<?php

declare(strict_types=1);

$unit_text = 'events/sec';

$stats_list = [
    'bytes' => [
        'stat' => 'nr_throttled',
        'descr' => 'Throttled',
    ],
];

require 'oslv_monitor-common.inc.php';
