<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use LibreNMS\Enum\LoadBalancerType;

class DroppedBitsGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->requireType(LoadBalancerType::BandwidthController)->metricIdentity('loadbalancer');

        return [
            'dropped' => new DataSeries(
                $metric,
                'bytesdropped',
                __('graph.loadbalancer.dropped'),
                'bps',
                8,
                new SeriesStyle(SeriesRole::Error, fill: true, maxFill: true),
            ),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: 'bps');
    }
}
