<?php

namespace App\Graphs\Vpntunnel;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

class PktsGraph extends VpntunnelGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric();

        return [
            'in' => new DataSeries($metric, 'TunInPkts', __('graph.series.in'), 'pps',
                style: new SeriesStyle(SeriesRole::PacketsIn, fill: true, maxFill: true)),
            'out' => new DataSeries($metric, 'TunOutPkts', __('graph.series.out'), 'pps',
                style: new SeriesStyle(SeriesRole::PacketsOut, fill: true, maxFill: true, invert: true)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(legendTitle: __('graph.port.packets'));
    }
}
