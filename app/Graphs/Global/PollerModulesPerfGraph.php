<?php

namespace App\Graphs\Global;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;
use App\Data\Graphing\SeriesSum;
use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Models\Device;

/**
 * Time taken by each poller module on all devices
 */
class PollerModulesPerfGraph extends GlobalGraph
{
    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        $hostnames = Device::pluck('hostname', 'device_id');
        $modules = array_keys(LibrenmsConfig::get('poller_modules', []));
        sort($modules);

        $series = [];
        foreach ($modules as $module) {
            $devices = [];
            foreach ($hostnames as $deviceId => $hostname) {
                $devices[] = $key = "{$module}_$deviceId";
                $series[$key] = new DataSeries(new MetricIdentity('poller_module', ['hostname' => $hostname, 'module' => $module]), 'poller', $hostname, 's', style: new SeriesStyle(hidden: true));
            }
            $series[$module] = new SeriesSum($devices, $module, 's', new SeriesStyle(stacked: true));
        }

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, unitsExponent: 0, legendTitle: __('graph.units.seconds'), palette: 'manycolours');
    }
}
