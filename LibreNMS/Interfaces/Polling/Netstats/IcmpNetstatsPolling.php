<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Netstats;

interface IcmpNetstatsPolling
{
    public function pollIcmpNetstats(array $oids): array;
}
