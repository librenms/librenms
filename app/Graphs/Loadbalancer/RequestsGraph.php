<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use LibreNMS\Enum\LoadBalancerType;

class RequestsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $lb = $this->requireType(LoadBalancerType::WideIp, LoadBalancerType::GslbPool);
        $metric = $lb->metricIdentity('loadbalancer');
        $series = [];

        if ($lb->type === LoadBalancerType::WideIp) {
            $series['requests'] = new DataSeries(
                $metric,
                'requests',
                __('graph.loadbalancer.requests'),
                '/s',
                style: new SeriesStyle(SeriesRole::Value),
            );
        }

        $series['resolved'] = new DataSeries(
            $metric,
            'resolved',
            __('graph.loadbalancer.resolved'),
            '/s',
            style: new SeriesStyle(SeriesRole::In, fill: true),
        );
        $series['dropped'] = new DataSeries(
            $metric,
            'dropped',
            __('graph.loadbalancer.dropped'),
            '/s',
            style: new SeriesStyle(SeriesRole::Error),
        );

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.loadbalancer.requests'));
    }
}
