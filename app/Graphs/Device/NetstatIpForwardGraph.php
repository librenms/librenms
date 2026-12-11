<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;

class NetstatIpForwardGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_ip_forward.title', ['device' => $this->device()->display]);
    }

    /**
     * @return \App\Data\Graphing\DataSeries[]
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-ip_forward');

        return [
            'ipCidrRouteNumber' => new DataSeries($metric, 'ipCidrRouteNumber', __('graph.device.netstat_ip_forward.cidr_routes')),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
