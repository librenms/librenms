<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use App\Data\Graphing\SeriesSum;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Exceptions\NoGraphData;

class BitsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        $lb = $this->requireType(
            LoadBalancerType::VirtualServer,
            LoadBalancerType::VirtualService,
            LoadBalancerType::Pool,
            LoadBalancerType::PoolMember,
            LoadBalancerType::RealServer,
            LoadBalancerType::BandwidthController,
        );

        if ($lb->type === LoadBalancerType::Pool) {
            $members = $this->poolMembers($lb);

            return $members->isNotEmpty() ? $this->multiBitsSeries($members) : throw new NoGraphData;
        }

        $metric = $lb->metricIdentity('loadbalancer');
        $series = [
            'in' => new DataSeries($metric, 'bytesin', __('graph.series.in'), 'bps', 8,
                new SeriesStyle(SeriesRole::In, fill: true, maxFill: true, percentileLines: true)),
        ];

        if ($lb->type !== LoadBalancerType::BandwidthController) {
            $series['out'] = new DataSeries($metric, 'bytesout', __('graph.series.out'), 'bps', 8,
                new SeriesStyle(SeriesRole::Out, fill: true, maxFill: true, invert: true, percentileLines: true));
        }

        return $series;
    }

    protected function options(): GraphOptions
    {
        $lb = $this->loadbalancer();

        if ($lb->type === LoadBalancerType::Pool) {
            return $this->multiBitsOptions();
        }

        if ($lb->type === LoadBalancerType::BandwidthController) {
            return new GraphOptions(scaleMin: 0, legendTitle: 'bps');
        }

        return GraphOptions::forTraffic();
    }
}
