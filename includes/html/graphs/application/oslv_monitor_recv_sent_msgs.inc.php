<?php

declare(strict_types=1);

$unit_text = 'msgs/sec';

$stats_list = [
    'received-messages' => [
        'stat' => 'received-messages',
        'descr' => 'Received',
    ],
    'sent-messages' => [
        'stat' => 'sent-messages',
        'descr' => 'Sent',
    ],
];

require 'oslv_monitor-common.inc.php';
