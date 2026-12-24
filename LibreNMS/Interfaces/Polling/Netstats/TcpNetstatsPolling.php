<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface TcpNetstatsPolling
{
    public function pollTcpNetstats(array $oids): array;
}
