<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Device;

class DeviceController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(DeviceResource::class, Device::query());
    }

    public function show(ResourceRequest $request, Device $device): DeviceResource
    {
        return $request->single(DeviceResource::class, $device);
    }
}
