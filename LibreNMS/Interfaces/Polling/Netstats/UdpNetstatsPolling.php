<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface UdpNetstatsPolling
{
    public function pollUdpNetstats(array $oids): array;
}
