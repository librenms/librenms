<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

/**
 * Round trip time of an SLA: the fastest and slowest probe of each interval with the range between them shaded,
 * the standard deviation and the average, which is stored apart from the others and left out when missing
 */
class SlaSpreadGraph extends SlaMetricGraph
{
    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $sla = $this->sla();
        $metric = $sla->metricIdentity($sla->rtt_type);

        return [
            // the band is drawn from the minimum to the maximum fields of the same metric
            'min' => new DataSeries($metric, 'MinRttUs', __('graph.device.sla.min'), 'ms', minField: 'MinRttUs', maxField: 'MaxRttUs',
                style: new SeriesStyle(SeriesRole::Muted, range: true)),
            'max' => new DataSeries($metric, 'MaxRttUs', __('graph.device.sla.max'), 'ms', style: new SeriesStyle(SeriesRole::Muted)),
            'avg' => new DataSeries($sla->metricIdentity(), 'rtt', __('graph.device.sla.avg'), 'ms', style: new SeriesStyle(SeriesRole::Value)),
            'stddev' => new DataSeries($metric, 'StdDevRttUs', __('graph.device.sla.stddev'), 'ms', style: new SeriesStyle(SeriesRole::Total)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, axisUnit: 'ms', unitsExponent: 0, verticalLabel: __('graph.device.sla.rtt'));
    }
}
