<?php

declare(strict_types=1);

namespace LibreNMS\Applications;

class Opensips extends ApplicationDefinition
{
    public const string TYPE = 'opensips';
    protected const ?string DOCS = 'Opensips';

    protected const array GRAPHS = [
        'load' => 'Load Average',
        'memory' => 'Memory',
        'openfiles' => 'Open files',
    ];
}
