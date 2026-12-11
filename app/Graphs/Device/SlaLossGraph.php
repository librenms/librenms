<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\Formula;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

/**
 * The percent of the probes of an SLA that got no response
 */
class SlaLossGraph extends SlaMetricGraph
{
    /**
     * @return DataSeries[]
     */
    public function getSeries(): array
    {
        $sla = $this->sla();

        return [
            'loss' => new DataSeries($sla->metricIdentity($sla->rtt_type),
                new Formula('ProbeLoss', 'ProbeResponses', 'ProbeLoss', '+', '/', 100, '*'),
                __('graph.device.sla.loss'), '%', style: new SeriesStyle(SeriesRole::Loss, fill: true)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, verticalLabel: __('graph.device.sla.loss_axis'));
    }
}
