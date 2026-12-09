<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\ArpEntryResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Ipv4Mac;

class ArpEntryController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        $this->authorize('viewAny', Ipv4Mac::class);
        $request->allowIncludes(['device', 'port']);

        return ArpEntryResource::collection($request->paginate(
            Ipv4Mac::query()->hasAccess($request->user()),
            sorts: [
                'ipAddress' => 'ipv4_address',
                'macAddress' => 'mac_address',
                'vrfName' => 'context_name',
            ],
            filters: [
                'id' => 'id',
                'search' => 'search',
                'device' => 'device_id',
                'port' => 'port_id',
                'ipAddress' => 'ipv4_address',
                'macAddress' => ['mac_address', ResourceRequest::macAddressFilter()],
                'vrfName' => 'context_name',
            ],
        ));
    }

    public function show(ResourceRequest $request, Ipv4Mac $arpEntry): ArpEntryResource
    {
        $this->authorize('view', $arpEntry);
        $request->allowIncludes(['device', 'port']);

        return new ArpEntryResource($arpEntry);
    }
}
