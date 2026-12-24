<?php

declare(strict_types=1);

$descr = 'Uptime';
$stat = 'start_since';

$munge = true;
$unit_text = 'days';

require 'php-fpm-include.php';

require 'includes/html/graphs/generic_stats.inc.php';
