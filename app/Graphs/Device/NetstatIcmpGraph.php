<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

class NetstatIcmpGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_icmp.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-icmp');
        $outbound = new SeriesStyle(invert: true);

        return [
            'icmpInMsgs' => new DataSeries($metric, 'icmpInMsgs', __('graph.device.netstat_icmp.in_msgs')),
            'icmpOutMsgs' => new DataSeries($metric, 'icmpOutMsgs', __('graph.device.netstat_icmp.out_msgs'), style: $outbound),
            'icmpInErrors' => new DataSeries($metric, 'icmpInErrors', __('graph.device.netstat_icmp.in_errors')),
            'icmpOutErrors' => new DataSeries($metric, 'icmpOutErrors', __('graph.device.netstat_icmp.out_errors'), style: $outbound),
            'icmpInEchos' => new DataSeries($metric, 'icmpInEchos', __('graph.device.netstat_icmp.in_echos')),
            'icmpOutEchos' => new DataSeries($metric, 'icmpOutEchos', __('graph.device.netstat_icmp.out_echos'), style: $outbound),
            'icmpInEchoReps' => new DataSeries($metric, 'icmpInEchoReps', __('graph.device.netstat_icmp.in_echo_reps')),
            'icmpOutEchoReps' => new DataSeries($metric, 'icmpOutEchoReps', __('graph.device.netstat_icmp.out_echo_reps'), style: $outbound),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
