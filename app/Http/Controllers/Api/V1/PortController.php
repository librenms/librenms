<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\PortResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Http\JsonResponse;

class PortController extends Controller
{
    /**
     * All ports, or the ports of one device for the device's ports relationship.
     */
    public function index(ResourceRequest $request, ?Device $device = null): ResourceCollection
    {
        if ($device instanceof Device) {
            $this->authorize('view', $device);
        }

        return $request->collection(PortResource::class, Port::query()
            ->when($device, fn ($query) => $query->where('ports.device_id', $device->device_id)));
    }

    public function show(ResourceRequest $request, Port $port): PortResource
    {
        return $request->single(PortResource::class, $port);
    }

    public function related(ResourceRequest $request, Port $port, string $relationship): JsonApiResource|JsonResponse
    {
        return $request->related(PortResource::class, $port, $relationship);
    }
}
