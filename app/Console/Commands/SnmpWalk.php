<?php

declare(strict_types=1);

namespace App\Console\Commands;

class SnmpWalk extends SnmpFetch
{
    protected $name = 'snmp:walk';
}
