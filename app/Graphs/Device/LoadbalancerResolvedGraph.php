<?php

declare(strict_types=1);

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesSum;

class LoadbalancerResolvedGraph extends LoadbalancerGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        return $this->multiMetricSeries($this->loadbalancers(), 'loadbalancer', 'resolved');
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.loadbalancer.resolved'), palette: 'manycolours');
    }
}
