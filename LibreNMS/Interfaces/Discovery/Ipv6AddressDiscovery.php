<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;
use LibreNMS\Exceptions\DataSourceUnavailable;

interface Ipv6AddressDiscovery
{
    /**
     * Discover a Collection of Ipv6Address models.
     * The keys have no meaning, the module matches the models to the saved addresses
     * ipv6_network_id is optional and will be filled by the module
     * ::1 will be filtered by the module as well
     * A VRF context that did not answer keeps its saved addresses
     *
     * @return Collection<\App\Models\Ipv6Address>
     *
     * @throws DataSourceUnavailable when the device did not answer, existing addresses are kept
     */
    public function discoverIpv6Addresses(): Collection;
}
