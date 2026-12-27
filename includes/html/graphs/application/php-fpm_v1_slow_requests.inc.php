<?php

declare(strict_types=1);

$descr = 'Slow Requests';
$stat = 'slow_requests';
$unit_text = 'Requests/S';

require 'php-fpm-include.php';

require 'includes/html/graphs/generic_stats.inc.php';
