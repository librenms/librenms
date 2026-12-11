<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

class NetstatSnmpGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_snmp.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-snmp');
        $outbound = new SeriesStyle(invert: true);

        return [
            'snmpInTraps' => new DataSeries($metric, 'snmpInTraps', __('graph.device.netstat_snmp.in_traps')),
            'snmpOutTraps' => new DataSeries($metric, 'snmpOutTraps', __('graph.device.netstat_snmp.out_traps'), style: $outbound),
            'snmpInTotalReqVars' => new DataSeries($metric, 'snmpInTotalReqVars', __('graph.device.netstat_snmp.in_total_req_vars')),
            'snmpInTotalSetVars' => new DataSeries($metric, 'snmpInTotalSetVars', __('graph.device.netstat_snmp.in_total_set_vars')),
            'snmpOutGetResponses' => new DataSeries($metric, 'snmpOutGetResponses', __('graph.device.netstat_snmp.out_get_responses'), style: $outbound),
            'snmpOutSetRequests' => new DataSeries($metric, 'snmpOutSetRequests', __('graph.device.netstat_snmp.out_set_requests'), style: $outbound),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
