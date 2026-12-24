<?php

use LibreNMS\OS\InfineraGroove;

if ($os instanceof InfineraGroove) {
    $port_stats = $os->modifyPortData($port_stats);
}
