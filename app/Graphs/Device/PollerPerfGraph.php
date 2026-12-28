<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

/**
 * Time taken to poll the device
 */
class PollerPerfGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return $this->device()->display;
    }

    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        return [
            'poller' => new DataSeries($this->metric('poller'), 'poller', __('graph.device.poller_perf.time'), 's',
                style: new SeriesStyle(fill: true, rollingAverages: true, percentileLines: true)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(
            legendTitle: __('graph.units.seconds'),
            palette: 'stats',
            percentiles: GraphOptions::statsPercentiles(),
        );
    }
}
