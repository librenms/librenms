<?php

declare(strict_types=1);

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesSum;
use LibreNMS\Enum\LoadBalancerType;

class LoadbalancerBitsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        return $this->multiBitsSeries(
            $this->loadbalancers(
                LoadBalancerType::VirtualServer,
                LoadBalancerType::VirtualService,
                LoadBalancerType::PoolMember,
                LoadBalancerType::RealServer,
                LoadBalancerType::BandwidthController,
            ),
            bidirectional: $this->lbType() !== LoadBalancerType::BandwidthController,
        );
    }

    protected function options(): GraphOptions
    {
        return $this->multiBitsOptions(
            bidirectional: $this->lbType() !== LoadBalancerType::BandwidthController,
        );
    }
}
