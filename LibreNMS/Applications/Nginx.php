<?php

declare(strict_types=1);

namespace LibreNMS\Applications;

class Nginx extends ApplicationDefinition
{
    public const string TYPE = 'nginx';
    protected const ?string DOCS = 'NGINX';

    protected const array GRAPHS = [
        'connections' => 'nginx Connections',
        'req' => 'nginx requests',
    ];
}
