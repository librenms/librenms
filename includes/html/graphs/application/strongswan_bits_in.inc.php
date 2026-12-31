<?php

declare(strict_types=1);

$unit_text = 'Inbound bits/s';
$unitlen = 15;
$bigdescrlen = 18;
$smalldescrlen = 18;

$multiplier = 8;     // bytes/s -> bits/s
$rrdVar = 'bytes_in';

require 'strongswan-common.inc.php';
