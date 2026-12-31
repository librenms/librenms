<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use App\Data\Graphing\SeriesSum;
use LibreNMS\Enum\LoadBalancerType;

class CurrconnsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        $lb = $this->loadbalancer();

        if ($lb->type === LoadBalancerType::Pool) {
            $members = $this->poolMembers($lb);
            if ($members->isNotEmpty()) {
                return $this->multiMetricSeries($members, 'loadbalancer_currconns', 'curconns');
            }
        }

        return [
            'currconns' => new DataSeries(
                $lb->metricIdentity('loadbalancer_currconns'),
                'curconns',
                __('graph.loadbalancer.current_connections'),
                style: new SeriesStyle(SeriesRole::In, fill: true, maxFill: true),
            ),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.loadbalancer.current_connections'), palette: 'manycolours');
    }
}
