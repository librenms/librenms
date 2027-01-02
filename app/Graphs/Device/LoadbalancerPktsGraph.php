<?php

declare(strict_types=1);

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesSum;
use LibreNMS\Enum\LoadBalancerType;

class LoadbalancerPktsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        return $this->multiPktsSeries(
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
        return new GraphOptions(legendTitle: __('graph.port.packets'));
    }
}
