<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface PoeDiscovery
{
    /**
     * Discover the ports that supply power over Ethernet, with their current readings.
     * Set port_id and poe_index, the index of the port in the device's PoE table that polling keys its readings by.
     *
     * @return Collection<int, PortPoe>
     *
     * @throws SnmpConnectionException when the device did not answer, the discovered ports are kept
     */
    public function discoverPoe(): Collection;
}
