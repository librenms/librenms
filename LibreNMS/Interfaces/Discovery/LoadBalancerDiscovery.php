<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface LoadBalancerDiscovery
{
    /**
     * Discover load balancer objects for this device.
     *
     * @return Collection<int, Loadbalancer>
     *
     * @throws SnmpConnectionException when the device did not answer, existing rows are kept
     */
    public function discoverLoadBalancers(): Collection;
}
