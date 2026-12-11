<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\Formula;
use App\Data\Graphing\GraphOptions;

class NetstatIpFragGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_ip_frag.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-ip');

        // each series is the percent of ipInDelivers, as the legacy graph drew it
        $percent = fn (string $field, string $label): \App\Data\Graphing\DataSeries => new DataSeries(
            $metric,
            new Formula($field, 'ipInDelivers', '/', 100, '*'),
            __($label),
            '%',
        );

        return [
            'ipFragOKs' => $percent('ipFragOKs', 'graph.device.netstat_ip_frag.frag_oks'),
            'ipFragFails' => $percent('ipFragFails', 'graph.device.netstat_ip_frag.frag_fails'),
            'ipReasmOKs' => $percent('ipReasmOKs', 'graph.device.netstat_ip_frag.reasm_oks'),
            'ipReasmFails' => $percent('ipReasmFails', 'graph.device.netstat_ip_frag.reasm_fails'),
            'ipFragCreates' => $percent('ipFragCreates', 'graph.device.netstat_ip_frag.frag_creates'),
            'ipReasmReqds' => $percent('ipReasmReqds', 'graph.device.netstat_ip_frag.reasm_reqds'),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
