<?php

namespace App\Graphs\Global;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\GraphPageContext;
use App\Data\Graphing\SeriesRole;
use App\Data\Graphing\SeriesStyle;
use App\Data\Graphing\SeriesSum;
use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Validation\Rule;

/**
 * Time taken to poll all devices and the average device, only that of one poller module with the module input
 */
class PollerPerfGraph extends GlobalGraph
{
    protected function validation(): array
    {
        return ['module' => ['nullable', Rule::in(array_keys(LibrenmsConfig::get('poller_modules', [])))]];
    }

    public function getTitle(): string
    {
        $module = $this->module();

        return $module === null ? parent::getTitle() : __('graph.global.poller_module', ['module' => $module]);
    }

    public function getPageContext(): GraphPageContext
    {
        return new GraphPageContext(subtitle: $this->module() === null ? null : $this->getTitle());
    }

    /**
     * @return array<string, DataSeries|SeriesSum>
     */
    public function getSeries(): array
    {
        $module = $this->module();
        $series = [];
        foreach (Device::pluck('hostname', 'device_id') as $deviceId => $hostname) {
            $metric = $module === null
                ? new MetricIdentity('poller', ['hostname' => $hostname])
                : new MetricIdentity('poller_module', ['hostname' => $hostname, 'module' => $module]);
            $series["device_$deviceId"] = new DataSeries($metric, 'poller', $hostname, 's', style: new SeriesStyle(hidden: true));
        }

        $devices = array_keys($series);
        $series['total'] = new SeriesSum($devices, __('graph.legend.total'), 's', new SeriesStyle(SeriesRole::Total, stacked: true));
        $series['average'] = new SeriesSum($devices, __('graph.global.device_avg'), 's', new SeriesStyle(SeriesRole::Value), average: true);

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, unitsExponent: 0, legendTitle: __('graph.units.seconds'));
    }

    private function module(): ?string
    {
        return $this->params->input->string('module') ?: null;
    }
}
