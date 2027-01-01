<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Data\TimeSeries\MetricCollector;
use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface LoadBalancerPolling
{
    /**
     * Poll enabled load balancer objects, updating their status/extra attributes and recording metrics.
     *
     * @param  Collection<int, Loadbalancer>  $loadbalancers
     * @param  MetricCollector<Loadbalancer>  $metrics
     *
     * @throws SnmpConnectionException when the device did not answer, existing status is kept
     */
    public function pollLoadBalancers(Collection $loadbalancers, MetricCollector $metrics): void;
}
