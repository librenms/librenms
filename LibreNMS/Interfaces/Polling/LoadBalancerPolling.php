<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Models\Component;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;

interface LoadBalancerPolling
{
    /**
     * Component types owned by this OS for the loadbalancers module.
     *
     * @return list<string>
     */
    public static function loadBalancerTypes(): array;

    /**
     * Poll enabled load balancer components, updating their status/prefs and writing metrics.
     *
     * @param  Collection<int, Component>  $components  enabled components with prefs loaded
     *
     * @throws SnmpConnectionException when the device did not answer, existing status is kept
     */
    public function pollLoadBalancers(Collection $components, WriteInterface $datastore): void;
}
