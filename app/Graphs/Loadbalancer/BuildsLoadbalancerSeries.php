<?php

declare(strict_types=1);

namespace App\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use App\Data\Graphing\SeriesSum;
use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Enum\LoadBalancerType;

/**
 * Shared series builders for graphs covering multiple load balancer items.
 * When more than MAX_INDIVIDUAL_SERIES items exist, individual series are hidden and summed into totals.
 */
trait BuildsLoadbalancerSeries
{
    private const int MAX_INDIVIDUAL_SERIES = 20;

    /**
     * @param  Collection<int, Loadbalancer>  $items
     * @return array<string, DataSeries|SeriesSum>
     */
    protected function multiBitsSeries(Collection $items, bool $bidirectional = true): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $collapse = $items->count() > self::MAX_INDIVIDUAL_SERIES;
        $series = [];
        $in = [];
        $out = [];

        foreach ($items as $item) {
            $metric = $item->metricIdentity('loadbalancer');
            $label = $this->loadbalancerLabel($item);
            $inKey = "in_$item->id";
            $in[] = $inKey;

            if ($bidirectional) {
                $outKey = "out_$item->id";
                $out[] = $outKey;
                $series[$inKey] = new DataSeries(
                    $metric,
                    'bytesin',
                    $label . ' ' . __('graph.series.in'),
                    'bps',
                    8,
                    $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::In, stacked: true),
                );
                $series[$outKey] = new DataSeries(
                    $metric,
                    'bytesout',
                    $label . ' ' . __('graph.series.out'),
                    'bps',
                    8,
                    $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::Out, stacked: true, invert: true),
                );
            } else {
                $series[$inKey] = new DataSeries(
                    $metric,
                    'bytesin',
                    $label,
                    'bps',
                    8,
                    $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::In, stacked: true),
                );
            }
        }

        if ($bidirectional) {
            $series['in'] = new SeriesSum(
                $in,
                __('graph.series.total_in'),
                'bps',
                $collapse
                    ? new SeriesStyle(SeriesRole::In, fill: true, percentileLines: true)
                    : new SeriesStyle(legendOnly: true, percentileLines: true),
            );
            $series['out'] = new SeriesSum(
                $out,
                __('graph.series.total_out'),
                'bps',
                $collapse
                    ? new SeriesStyle(SeriesRole::Out, fill: true, invert: true, percentileLines: true)
                    : new SeriesStyle(invert: true, legendOnly: true, percentileLines: true),
            );
            $series['aggregate'] = new SeriesSum(['in', 'out'], __('graph.series.aggregate'), 'bps', new SeriesStyle(legendOnly: true));
        } elseif ($collapse || $items->count() > 1) {
            $series['total'] = new SeriesSum(
                $in,
                __('graph.legend.total'),
                'bps',
                $collapse ? new SeriesStyle(SeriesRole::In, fill: true) : new SeriesStyle(legendOnly: true),
            );
        }

        return $series;
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     * @return array<string, DataSeries|SeriesSum>
     */
    protected function multiPktsSeries(Collection $items, bool $bidirectional = true): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $collapse = $items->count() > self::MAX_INDIVIDUAL_SERIES;
        $series = [];
        $in = [];
        $out = [];

        foreach ($items as $item) {
            $metric = $item->metricIdentity('loadbalancer');
            $label = $this->loadbalancerLabel($item);
            $inKey = "in_$item->id";
            $in[] = $inKey;

            if ($bidirectional) {
                $outKey = "out_$item->id";
                $out[] = $outKey;
                $series[$inKey] = new DataSeries(
                    $metric,
                    'pktsin',
                    $label . ' ' . __('graph.series.in'),
                    'pps',
                    style: $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::PacketsIn, stacked: true),
                );
                $series[$outKey] = new DataSeries(
                    $metric,
                    'pktsout',
                    $label . ' ' . __('graph.series.out'),
                    'pps',
                    style: $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::PacketsOut, stacked: true, invert: true),
                );
            } else {
                $series[$inKey] = new DataSeries(
                    $metric,
                    'pktsin',
                    $label,
                    'pps',
                    style: $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle(SeriesRole::PacketsIn, stacked: true),
                );
            }
        }

        if ($bidirectional) {
            $series['in'] = new SeriesSum(
                $in,
                __('graph.series.total_in'),
                'pps',
                $collapse ? new SeriesStyle(SeriesRole::PacketsIn, fill: true) : new SeriesStyle(legendOnly: true),
            );
            $series['out'] = new SeriesSum(
                $out,
                __('graph.series.total_out'),
                'pps',
                $collapse ? new SeriesStyle(SeriesRole::PacketsOut, fill: true, invert: true) : new SeriesStyle(invert: true, legendOnly: true),
            );
        } elseif ($collapse || $items->count() > 1) {
            $series['total'] = new SeriesSum(
                $in,
                __('graph.legend.total'),
                'pps',
                $collapse ? new SeriesStyle(SeriesRole::PacketsIn, fill: true) : new SeriesStyle(legendOnly: true),
            );
        }

        return $series;
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     * @return array<string, DataSeries|SeriesSum>
     */
    protected function multiMetricSeries(
        Collection $items,
        string $field,
        string $unit = '',
        float $scale = 1,
        ?SeriesRole $totalRole = null,
    ): array {
        if ($items->isEmpty()) {
            return [];
        }

        $collapse = $items->count() > self::MAX_INDIVIDUAL_SERIES;
        $series = [];
        $keys = [];

        foreach ($items as $item) {
            $key = "lb_$item->id";
            $keys[] = $key;
            $series[$key] = new DataSeries(
                $item->metricIdentity('loadbalancer'),
                $field,
                $this->loadbalancerLabel($item),
                $unit,
                $scale,
                $collapse ? new SeriesStyle(hidden: true) : new SeriesStyle,
            );
        }

        if ($collapse || $items->count() > 1) {
            $series['total'] = new SeriesSum(
                $keys,
                __('graph.legend.total'),
                $unit,
                $collapse ? new SeriesStyle($totalRole ?? SeriesRole::In, fill: true) : new SeriesStyle(legendOnly: true),
            );
        }

        return $series;
    }

    protected function multiBitsOptions(bool $bidirectional = true): GraphOptions
    {
        return $bidirectional
            ? GraphOptions::forTraffic(series: ['in', 'out'])
            : new GraphOptions(scaleMin: 0, legendTitle: 'bps');
    }

    protected function loadbalancerLabel(Loadbalancer $item): string
    {
        if ($item->type === LoadBalancerType::PoolMember && $item->port !== null && ! str_ends_with($item->name, ':' . $item->port)) {
            return "{$item->name}:{$item->port}";
        }

        return $item->name;
    }
}
