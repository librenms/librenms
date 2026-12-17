<?php

namespace LibreNMS\Polling\Method\Config;

final readonly class EyepowerConfig extends PollingMethodConfig
{
    public function __construct(public string $hostname, public int $port, public int $timeout)
    {
    }
}
