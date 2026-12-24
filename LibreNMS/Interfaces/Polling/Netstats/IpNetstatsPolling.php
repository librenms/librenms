<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface IpNetstatsPolling
{
    public function pollIpNetstats(array $oids): array;
}
