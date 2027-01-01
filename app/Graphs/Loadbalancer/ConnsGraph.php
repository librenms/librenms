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

class ConnsGraph extends LoadbalancerGraph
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
        );

        if ($lb->type === LoadBalancerType::Pool) {
            $members = $this->poolMembers($lb);

            return $members->isNotEmpty() ? $this->multiMetricSeries($members, 'totconns', '/s') : throw new NoGraphData;
        }

        return [
            'conns' => new DataSeries(
                $lb->metricIdentity('loadbalancer'),
                'totconns',
                __('graph.loadbalancer.connections'),
                '/s',
                style: new SeriesStyle(SeriesRole::In, fill: true, maxFill: true),
            ),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.loadbalancer.connections'));
    }
}
