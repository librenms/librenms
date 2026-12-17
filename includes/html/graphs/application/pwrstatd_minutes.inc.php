<?php

declare(strict_types=1);

$unit_text = 'Minutes';
$unitlen = 20;
$bigdescrlen = 25;
$smalldescrlen = 25;

$rrdArray = [
    'mruntime' => ['descr' => 'PSU Battery Runtime'],
];

require 'pwrstatd-common.inc.php';
