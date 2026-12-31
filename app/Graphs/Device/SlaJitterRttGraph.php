<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

/**
 * Round trip jitter of an SLA, the mean and the peak to peak variation between probes
 */
class SlaJitterRttGraph extends SlaMetricGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->sla()->metricIdentity('jitter');

        return [
            'jitter' => new DataSeries($metric, 'JitterRtt', __('graph.device.sla.jitter_rtt'), 'ms', style: new SeriesStyle(SeriesRole::Value)),
            'peak' => new DataSeries($metric, 'PeakToPeakJitterRtt', __('graph.device.sla.peak_to_peak'), 'ms', style: new SeriesStyle(SeriesRole::Total)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, axisUnit: 'ms', unitsExponent: 0, verticalLabel: __('graph.device.sla.jitter'));
    }
}
