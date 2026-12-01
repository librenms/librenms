<?php

namespace LibreNMS\Interfaces\Polling;

use App\Models\Port;

interface PortDataSource
{
    /**
     * Return interface identities and properties, including speed and duplex.
     * Throw when a failed or incomplete read makes it unsafe to retire missing ports.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public function discoverPorts(): array;

    /**
     * Return measurements for discovered interfaces, keyed by their inventory index.
     *
     * @param  array<int, Port>  $ports  Enabled ports indexed by ifIndex.
     * @return array<int, array<string, mixed>>
     */
    public function pollPorts(array $ports, bool $selected): array;
}
