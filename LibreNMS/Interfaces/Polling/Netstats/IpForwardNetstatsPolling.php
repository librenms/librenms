<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface IpForwardNetstatsPolling
{
    public function pollIpForwardNetstats(array $oids): array;
}
