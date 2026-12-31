<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\DeviceGroupResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\DeviceGroup;

class DeviceGroupController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(DeviceGroupResource::class, DeviceGroup::query());
    }

    public function show(ResourceRequest $request, DeviceGroup $deviceGroup): DeviceGroupResource
    {
        return $request->single(DeviceGroupResource::class, $deviceGroup);
    }
}
