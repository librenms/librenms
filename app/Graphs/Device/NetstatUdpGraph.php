<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

class NetstatUdpGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_udp.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-udp');

        return [
            'udpInDatagrams' => new DataSeries($metric, 'udpInDatagrams', __('graph.device.netstat_udp.in_datagrams')),
            'udpOutDatagrams' => new DataSeries($metric, 'udpOutDatagrams', __('graph.device.netstat_udp.out_datagrams'), style: new SeriesStyle(invert: true)),
            'udpInErrors' => new DataSeries($metric, 'udpInErrors', __('graph.device.netstat_udp.in_errors')),
            'udpNoPorts' => new DataSeries($metric, 'udpNoPorts', __('graph.device.netstat_udp.no_ports')),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
