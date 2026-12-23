<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;
use LibreNMS\Exceptions\DataSourceUnavailable;

interface Ipv4AddressDiscovery
{
    /**
     * Discover a Collection of Ipv4Address models.
     * The keys have no meaning, the module matches the models to the saved addresses
     * ipv4_prefixlen can be a prefix length or a dotted netmask, the module converts it
     * ipv4_network_id is optional and will be filled by the module
     * ::1 will be filtered by the module as well
     * A VRF context that did not answer keeps its saved addresses
     *
     * @return Collection<\App\Models\Ipv4Address>
     *
     * @throws DataSourceUnavailable when the device did not answer, existing addresses are kept
     */
    public function discoverIpv4Addresses(): Collection;
}
