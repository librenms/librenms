<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface SnmpNetstatsPolling
{
    public function pollSnmpNetstats(array $oids): array;
}
