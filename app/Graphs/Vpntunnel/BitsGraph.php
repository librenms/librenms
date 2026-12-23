<?php

namespace App\Graphs\Vpntunnel;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

class BitsGraph extends VpntunnelGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric();

        return [
            'in' => new DataSeries($metric, 'TunInOctets', __('graph.series.in'), 'bps', 8,
                new SeriesStyle(SeriesRole::In, fill: true, maxFill: true, percentileLines: true)),
            'out' => new DataSeries($metric, 'TunOutOctets', __('graph.series.out'), 'bps', 8,
                new SeriesStyle(SeriesRole::Out, fill: true, maxFill: true, invert: true, percentileLines: true)),
        ];
    }

    protected function options(): GraphOptions
    {
        return GraphOptions::forTraffic();
    }
}
