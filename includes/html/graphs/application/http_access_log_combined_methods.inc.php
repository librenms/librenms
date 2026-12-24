<?php

declare(strict_types=1);

$unit_text = 'Count';

$stats_list = [
    'CONNECT' => [
        'stat' => 'CONNECT',
        'descr' => 'CONNECT',
    ],
    'DELETE' => [
        'stat' => 'DELETE',
        'descr' => 'DELETE',
    ],
    'GET' => [
        'stat' => 'GET',
        'descr' => 'GET',
    ],
    'HEAD' => [
        'stat' => 'HEAD',
        'descr' => 'HEAD',
    ],
    'OPTIONS' => [
        'stat' => 'OPTIONS',
        'descr' => 'OPTIONS',
    ],
    'PATCH' => [
        'stat' => 'PATCH',
        'descr' => 'PATCH',
    ],
    'POST' => [
        'stat' => 'POST',
        'descr' => 'POST',
    ],
    'PUT' => [
        'stat' => 'PUT',
        'descr' => 'PUT',
    ],
];

require 'http_access_log_combined-common.inc.php';
