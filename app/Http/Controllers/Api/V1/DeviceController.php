<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertSchedule;
use App\Models\Device;

class DeviceController extends Controller
{
    /**
     * All devices, or the devices of one maintenance schedule for the schedule's devices relationship.
     */
    public function index(ResourceRequest $request, ?AlertSchedule $maintenanceSchedule = null): ResourceCollection
    {
        if ($maintenanceSchedule instanceof AlertSchedule) {
            $this->authorize('view', $maintenanceSchedule);
        }

        return $request->collection(DeviceResource::class, Device::query()
            ->when($maintenanceSchedule, fn ($query) => $query->whereHas('alertSchedules', fn ($schedules) => $schedules->whereKey($maintenanceSchedule->schedule_id))));
    }

    public function show(ResourceRequest $request, Device $device): DeviceResource
    {
        return $request->single(DeviceResource::class, $device);
    }
}
