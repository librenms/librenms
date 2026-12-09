<?php

declare(strict_types=1);

$unit_text = 'faults';

$stats_list = [
    'copy-on-write-faults' => [
        'stat' => 'copy-on-write-faults',
        'descr' => 'COW Faults',
    ],
];

require 'poudriere-common.inc.php';
