<?php

namespace App\Http\Controllers\Device;

use App\Discovery\CustomSensors;
use App\Models\Customoid;
use App\Models\Device;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use LibreNMS\Enum\SensorType;

class EditCustomoidsController
{
    use AuthorizesRequests;

    public function index(Device $device): View
    {
        $this->authorize('update', $device);

        return view('device.edit.customoids', [
            'device' => $device,
            'customoids' => $device->customoids()->orderBy('customoid_descr')->get(),
            'sensors' => $device->sensors()->where('sensor_source', CustomSensors::SOURCE)->get()->keyBy('sensor_index'),
            'classes' => collect(SensorType::cases())->reject(SensorType::State)->sortBy->label(),
            'canCreate' => auth()->user()->can('create', Customoid::class),
        ]);
    }
}
