<?php

declare(strict_types=1);

$ds_in = 'TotalRequests';
$ds_out = 'TotalResponses';

$colour_area_in = 'AA66AA';
$colour_line_in = '330033';
$colour_area_out = 'FFDD88';
$colour_line_out = 'FF6600';

$colour_area_in_max = 'cc88cc';
$colour_area_out_max = 'FFefaa';

$in_text = 'Requests';
$out_text = 'Responses';

$graph_max = 1;
$unit_text = '';

require 'includes/html/graphs/generic_duplex.inc.php';
