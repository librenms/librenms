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

class PktsGraph extends LoadbalancerGraph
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

            return $members->isNotEmpty() ? $this->multiPktsSeries($members) : throw new NoGraphData;
        }

        $metric = $lb->metricIdentity('loadbalancer');
        $series = [
            'in' => new DataSeries($metric, 'pktsin', __('graph.series.in'), 'pps',
                style: new SeriesStyle(SeriesRole::PacketsIn, fill: true, maxFill: true)),
        ];

        if ($lb->type !== LoadBalancerType::BandwidthController) {
            $series['out'] = new DataSeries($metric, 'pktsout', __('graph.series.out'), 'pps',
                style: new SeriesStyle(SeriesRole::PacketsOut, fill: true, maxFill: true, invert: true));
        }

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(legendTitle: __('graph.port.packets'));
    }
}
