<?php

declare(strict_types=1);

$unit_text = 'kilobytes';

$stats_list = [
    'stack-size' => [
        'stat' => 'stack-size',
        'descr' => 'Stack Size',
    ],
    'data-size' => [
        'stat' => 'data-size',
        'descr' => 'Data Size',
    ],
    'text-size' => [
        'stat' => 'text-size',
        'descr' => 'Text Size',
    ],
];

require 'poudriere-common.inc.php';
