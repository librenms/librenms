<?php

declare(strict_types=1);

namespace App\Console\Commands;

class SnmpGet extends SnmpFetch
{
    protected $name = 'snmp:get';
}
