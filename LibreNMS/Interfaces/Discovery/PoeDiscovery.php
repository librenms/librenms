<?php

namespace LibreNMS\Interfaces\Discovery;

use App\Models\PortPoe;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface PoeDiscovery
{
    /**
     * Discover the ports that provide PoE readings.
     *
     * @return Collection<int, PortPoe>
     *
     * @throws SnmpConnectionException when the device could not be checked for PoE
     */
    public function discoverPoe(): Collection;
}
