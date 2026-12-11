<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;

class NetstatIcmpInfoGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return __('graph.device.netstat_icmp_info.title', ['device' => $this->device()->display]);
    }

    /**
     * @return array<string, \App\Data\Graphing\DataSeries>
     */
    public function getSeries(): array
    {
        $metric = $this->metric('netstats-icmp');
        $outbound = new SeriesStyle(invert: true);

        return [
            'icmpInSrcQuenchs' => new DataSeries($metric, 'icmpInSrcQuenchs', __('graph.device.netstat_icmp_info.in_src_quenchs')),
            'icmpOutSrcQuenchs' => new DataSeries($metric, 'icmpOutSrcQuenchs', __('graph.device.netstat_icmp_info.out_src_quenchs'), style: $outbound),
            'icmpInRedirects' => new DataSeries($metric, 'icmpInRedirects', __('graph.device.netstat_icmp_info.in_redirects')),
            'icmpOutRedirects' => new DataSeries($metric, 'icmpOutRedirects', __('graph.device.netstat_icmp_info.out_redirects'), style: $outbound),
            'icmpInAddrMasks' => new DataSeries($metric, 'icmpInAddrMasks', __('graph.device.netstat_icmp_info.in_addr_masks')),
            'icmpOutAddrMasks' => new DataSeries($metric, 'icmpOutAddrMasks', __('graph.device.netstat_icmp_info.out_addr_masks'), style: $outbound),
            'icmpInAddrMaskReps' => new DataSeries($metric, 'icmpInAddrMaskReps', __('graph.device.netstat_icmp_info.in_addr_mask_reps')),
            'icmpOutAddrMaskReps' => new DataSeries($metric, 'icmpOutAddrMaskReps', __('graph.device.netstat_icmp_info.out_addr_mask_reps'), style: $outbound),
        ];
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0);
    }
}
