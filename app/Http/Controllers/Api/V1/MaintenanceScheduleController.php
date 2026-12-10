<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\MaintenanceScheduleResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertSchedule;

class MaintenanceScheduleController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(MaintenanceScheduleResource::class, AlertSchedule::query());
    }

    public function show(ResourceRequest $request, AlertSchedule $maintenanceSchedule): MaintenanceScheduleResource
    {
        return $request->single(MaintenanceScheduleResource::class, $maintenanceSchedule);
    }
}
