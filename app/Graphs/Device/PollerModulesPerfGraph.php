<?php

namespace App\Graphs\Device;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\SeriesStyle;
use LibreNMS\Enum\ProcessType;
use LibreNMS\Util\ModuleList;

/**
 * Time taken by each poller module enabled for the device
 */
class PollerModulesPerfGraph extends DeviceGraph
{
    public function getTitle(): string
    {
        return $this->device()->display;
    }

    /**
     * @return array<string, DataSeries>
     */
    public function getSeries(): array
    {
        $modules = (new ModuleList)->modulesWithStatus(ProcessType::Poller, $this->device());
        ksort($modules);

        $series = [];
        foreach ($modules as $module => $status) {
            if ($status->isEnabled()) {
                $series[$module] = new DataSeries($this->metric('poller_module', ['module' => $module]), 'poller', $module, 's', style: new SeriesStyle(stacked: true));
            }
        }

        return $series;
    }

    protected function options(): GraphOptions
    {
        return new GraphOptions(scaleMin: 0, legendTitle: __('graph.units.seconds'), palette: 'manycolours');
    }
}
