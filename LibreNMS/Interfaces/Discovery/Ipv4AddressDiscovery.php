<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface Ipv4AddressDiscovery
{
    /**
     * Discover a Collection of Ipv4Address models.
     * ipv4_prefixlen can be a prefix length or a dotted netmask, the module converts it
     * ipv4_network_id is optional and will be filled by the module
     * ::1 will be filtered by the module as well
     *
     * @return Collection<\App\Models\Ipv4Address>
     *
     * @throws SnmpConnectionException when the device did not answer, the discovered addresses are kept
     */
    public function discoverIpv4Addresses(): Collection;
}
