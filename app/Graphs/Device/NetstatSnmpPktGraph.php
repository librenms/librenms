<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;

class NetstatSnmpPktGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_snmp_pkt.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-snmp');

        return [
            'snmpInPkts' => new DataSeries($metric, 'snmpInPkts', __('graph.device.netstat_snmp_pkt.in_pkts'), style: new SeriesStyle(SeriesRole::PacketsIn, fill: true, maxFill: true)),
            'snmpOutPkts' => new DataSeries($metric, 'snmpOutPkts', __('graph.device.netstat_snmp_pkt.out_pkts'), style: new SeriesStyle(SeriesRole::PacketsOut, fill: true, maxFill: true, invert: true)),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
