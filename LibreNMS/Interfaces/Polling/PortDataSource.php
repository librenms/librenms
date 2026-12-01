<?php

namespace LibreNMS\Interfaces\Polling;

use App\Models\Port;

interface PortDataSource
{
    /**
     * Return interface identities and properties, including speed and duplex.
     * Throw when a failed or incomplete read makes it unsafe to retire missing ports.
     *
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    public function discoverPorts(): array;

    /**
     * Return measurements for discovered interfaces and their current identities.
     *
     * @param  list<Port>  $ports  Enabled ports.
     * @return list<array{ifIndex: int, ...<string, mixed>}>
     */
    public function pollPorts(array $ports, bool $selected): array;
}
