<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

class NetstatTcpGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_tcp.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-tcp');
        $outbound = new SeriesStyle(invert: true);

        return [
            'tcpInSegs' => new DataSeries($metric, 'tcpInSegs', __('graph.device.netstat_tcp.in_segs')),
            'tcpOutSegs' => new DataSeries($metric, 'tcpOutSegs', __('graph.device.netstat_tcp.out_segs'), style: $outbound),
            'tcpActiveOpens' => new DataSeries($metric, 'tcpActiveOpens', __('graph.device.netstat_tcp.active_opens')),
            'tcpPassiveOpens' => new DataSeries($metric, 'tcpPassiveOpens', __('graph.device.netstat_tcp.passive_opens')),
            'tcpAttemptFails' => new DataSeries($metric, 'tcpAttemptFails', __('graph.device.netstat_tcp.attempt_fails'), style: $outbound),
            'tcpEstabResets' => new DataSeries($metric, 'tcpEstabResets', __('graph.device.netstat_tcp.estab_resets')),
            'tcpRetransSegs' => new DataSeries($metric, 'tcpRetransSegs', __('graph.device.netstat_tcp.retrans_segs'), style: $outbound),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
