<?php

namespace App\View\Components\Device\Overview;

use App\Models\Device;
use App\Models\Sensor;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class Transceivers extends Component
{
    /** @var Collection<int|string, Collection<int, Sensor>> */
    public Collection $sensorsByIndex;

    public function __construct(public Device $device)
    {
        $this->sensorsByIndex = $device->sensors
            ->where('group', 'transceiver')
            ->toBase()
            ->filter(fn (Sensor $sensor): bool => $this->isDisplayableSensor($sensor))
            ->groupBy('entPhysicalIndex');
    }

    private function isDisplayableSensor(Sensor $sensor): bool
    {
        if ($sensor->entPhysicalIndex === null) {
            return false;
        }

        if ($sensor->sensor_class == 'temperature') {
            return true;
        }

        if ($sensor->sensor_class != 'dbm') {
            return false;
        }

        $description = strtolower((string) $sensor->sensor_descr);

        return str_contains($description, 'rx') || str_contains($description, 'receive');
    }

    public function render(): View|Closure|string
    {
        return view('components.device.overview.transceivers');
    }
}
