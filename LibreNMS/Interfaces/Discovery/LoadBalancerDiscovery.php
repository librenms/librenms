<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use App\Models\Component;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface LoadBalancerDiscovery
{
    /**
     * Component types owned by this OS for the loadbalancers module.
     *
     * @return list<string>
     */
    public static function loadBalancerTypes(): array;

    /**
     * Discover load balancer components for this device.
     * Each returned Component should be unsaved with its prefs relation populated (including UID and hash).
     *
     * @return Collection<int, Component>
     *
     * @throws SnmpConnectionException when the device did not answer, existing components are kept
     */
    public function discoverLoadBalancers(): Collection;
}
