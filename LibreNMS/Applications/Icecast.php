<?php

declare(strict_types=1);

namespace LibreNMS\Applications;

class Icecast extends ApplicationDefinition
{
    public const string TYPE = 'icecast';
    protected const ?string DOCS = 'Icecast';

    protected const array GRAPHS = [
        'cpuload' => 'CPU Load',
        'memoryusage' => 'Used Memory',
        'openfiles' => 'Open files',
    ];
}
