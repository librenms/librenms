<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\FdbEntryResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\PortsFdb;

class FdbEntryController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        $this->authorize('viewAny', PortsFdb::class);
        $request->allowIncludes(['device', 'port']);

        return FdbEntryResource::collection($request->paginate(
            PortsFdb::query()
                ->hasAccess($request->user())
                // eager loaded so includes don't N+1; the port display name also needs its device os
                ->with(['device', 'port', 'port.device']),
            sorts: [
                'macAddress' => 'mac_address',
                'vlan' => 'vlan',
                'createdAt' => 'created_at',
                'updatedAt' => 'updated_at',
            ],
            filters: [
                'id' => 'ports_fdb_id',
                'search' => 'search',
                'device' => 'device_id',
                'port' => 'port_id',
                'macAddress' => ['mac_address', ResourceRequest::macAddressFilter()],
                'vlan' => 'vlan',
            ],
        ));
    }

    public function show(ResourceRequest $request, PortsFdb $fdbEntry): FdbEntryResource
    {
        $this->authorize('view', $fdbEntry);
        $request->allowIncludes(['device', 'port']);

        return new FdbEntryResource($fdbEntry);
    }
}
