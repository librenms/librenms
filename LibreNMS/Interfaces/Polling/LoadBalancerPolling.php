<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;

interface LoadBalancerPolling
{
    /**
     * Poll enabled load balancer objects, updating their status/extra attributes and writing metrics.
     *
     * @param  Collection<int, Loadbalancer>  $loadbalancers
     *
     * @throws SnmpConnectionException when the device did not answer, existing status is kept
     */
    public function pollLoadBalancers(Collection $loadbalancers, WriteInterface $datastore): void;
}
