<?php

use LibreNMS\OS\InfineraGroove;

if ($os instanceof InfineraGroove) {
    $port_stats = $os->addClientPorts($port_stats);
}
