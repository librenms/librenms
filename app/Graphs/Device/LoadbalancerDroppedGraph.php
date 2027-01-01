<?php

declare(strict_types=1);

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesSum;
use LibreNMS\Enum\LoadBalancerType;

class LoadbalancerDroppedGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        return $this->multiMetricSeries(
            $this->loadbalancers(LoadBalancerType::WideIp, LoadBalancerType::GslbPool),
            'dropped',
            '/s',
            totalRole: SeriesRole::Error,
        );
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.loadbalancer.dropped'));
    }
}
