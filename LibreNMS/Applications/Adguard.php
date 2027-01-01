<?php

declare(strict_types=1);

namespace LibreNMS\Applications;

class Adguard extends ApplicationDefinition
{
    public const string TYPE = 'adguard';
    protected const ?string DOCS = 'AdGuard Home';
    protected const ?string NAME = 'AdGuard Home';

    protected const array GRAPHS = [
        'queries' => 'DNS queries vs blocked (filters)',
        'blocked' => 'Blocked query breakdown',
        'proc_time' => 'Average processing time',
        'protection' => 'Running / protection state',
    ];
}
