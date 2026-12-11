<?php

declare(strict_types=1);

$unit_text = 'Count';

$stats_list = [
    'user' => [
        'stat' => 'user',
        'descr' => 'UserPresent',
    ],
    'no_user' => [
        'stat' => 'no_user',
        'descr' => 'User!Present',
    ],
];

require 'http_access_log_combined-common.inc.php';
