<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use Illuminate\Http\JsonResponse;

class DeviceController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(DeviceResource::class, Device::query());
    }

    /**
     * The devices of one device group, for the group's devices relationship.
     */
    public function indexForDeviceGroup(ResourceRequest $request, DeviceGroup $deviceGroup): ResourceCollection
    {
        $this->authorize('view', $deviceGroup);

        return $request->collection(DeviceResource::class, Device::query()
            ->whereHas('groups', fn ($groups) => $groups->whereKey($deviceGroup->id)));
    }

    /**
     * The devices of one location, for the location's devices relationship.
     */
    public function indexForLocation(ResourceRequest $request, Location $location): ResourceCollection
    {
        $this->authorize('view', $location);

        return $request->collection(DeviceResource::class, Device::query()
            ->where('devices.location_id', $location->id));
    }

    public function show(ResourceRequest $request, Device $device): DeviceResource
    {
        return $request->single(DeviceResource::class, $device);
    }

    public function related(ResourceRequest $request, Device $device, string $relationship): JsonApiResource|JsonResponse
    {
        return $request->related(DeviceResource::class, $device, $relationship);
    }
}
