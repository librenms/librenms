<?php

namespace App\Graphs\Port;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

/**
 * Power over Ethernet draw of the port against its power budget
 */
class PoeGraph extends PortGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->port()->metricIdentity('port_poe');

        // the rrd keeps milliwatts
        return [
            'consumption' => new DataSeries($metric, 'PortConsumption', __('port.poe.consumption'), 'W', 0.001, new SeriesStyle(SeriesRole::Used, fill: true)),
            'peak' => new DataSeries($metric, 'PortMaxPwrDrawn', __('port.poe.peak'), 'W', 0.001, new SeriesStyle(SeriesRole::HighWarning)),
            'allocated' => new DataSeries($metric, 'PortPwrAllocated', __('port.poe.allocated'), 'W', 0.001),
            'available' => new DataSeries($metric, 'PortPwrAvailable', __('port.poe.available'), 'W', 0.001, new SeriesStyle(SeriesRole::Total)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.port.watts'), palette: 'blues');
    }
}
