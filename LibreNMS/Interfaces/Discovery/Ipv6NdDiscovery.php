<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;

interface Ipv6NdDiscovery
{
    /**
     * @return Collection<\App\Models\Ipv6Nd>
     */
    public function discoverIpv6Neighbor(): Collection;
}
