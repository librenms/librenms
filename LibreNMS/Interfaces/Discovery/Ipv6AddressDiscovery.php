<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface Ipv6AddressDiscovery
{
    /**
     * Discover a Collection of Ipv6Address models.
     * ipv6_network_id is optional and will be filled by the module
     * ::1 will be filtered by the module as well
     *
     * @return Collection<\App\Models\Ipv6Address>
     *
     * @throws SnmpConnectionException when the device did not answer, the discovered addresses are kept
     */
    public function discoverIpv6Addresses(): Collection;
}
