<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceJsonApi;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\PortResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Device;
use App\Models\Ipv4Mac;
use App\Models\IsisAdjacency;
use App\Models\Port;
use App\Models\PortsFdb;
use Illuminate\Http\JsonResponse;

class PortController extends Controller
{
    /**
     * All ports, or the ports of one device for the device's ports relationship.
     */
    public function index(ResourceRequest $request, ?Device $device = null): ResourceCollection
    {
        $this->authorize('viewAny', Port::class);
        if ($device) {
            $this->authorize('view', $device);
        }
        $request->allowIncludes(['device']);

        return PortResource::collection($request->paginate(
            Port::query()
                ->hasAccess($request->user())
                ->when($device, fn ($query) => $query->where('ports.device_id', $device->device_id))
                ->with('device'), // the display name depends on the device os
            sorts: [
                'name' => 'ifName',
                'description' => 'ifAlias',
                'ifIndex' => 'ifIndex',
                'ifDescr' => 'ifDescr',
                'interfaceType' => 'ifType',
                'administrativeStatus' => 'ifAdminStatus',
                'operationalStatus' => 'ifOperStatus',
                'speed' => 'ifSpeed',
            ],
            filters: [
                'id' => 'port_id',
                'search' => 'search',
                'device' => 'device_id',
                'name' => 'ifName',
                'description' => 'ifAlias',
                'ifIndex' => 'ifIndex',
                'ifDescr' => 'ifDescr',
                'interfaceType' => 'ifType',
                'administrativeStatus' => 'ifAdminStatus',
                'operationalStatus' => 'ifOperStatus',
                'speed' => 'ifSpeed',
                'duplex' => 'ifDuplex',
                'mtu' => 'ifMtu',
                'macAddress' => 'ifPhysAddress',
                'untaggedVlan' => 'ifVlan',
                'isPollingEnabled' => ['disabled', ResourceRequest::booleanFilter(inverted: true)],
                'isIgnored' => ['ignore', ResourceRequest::booleanFilter()],
                'isDeleted' => ['deleted', ResourceRequest::booleanFilter()],
            ],
        ));
    }

    public function show(ResourceRequest $request, Port $port): PortResource
    {
        $this->authorize('view', $port);
        $request->allowIncludes(['device']);

        return new PortResource($port);
    }

    /**
     * The local port of an IS-IS adjacency, for the adjacency's port relationship.
     */
    public function showForIsisAdjacency(ResourceRequest $request, IsisAdjacency $isisAdjacency): PortResource|JsonResponse
    {
        $this->authorize('view', $isisAdjacency);

        return $this->showRelated($request, $isisAdjacency->port);
    }

    /**
     * The port an FDB entry was learned on, for the entry's port relationship.
     */
    public function showForFdbEntry(ResourceRequest $request, PortsFdb $fdbEntry): PortResource|JsonResponse
    {
        $this->authorize('view', $fdbEntry);

        return $this->showRelated($request, $fdbEntry->port);
    }

    /**
     * The port an ARP entry was learned on, for the entry's port relationship.
     */
    public function showForArpEntry(ResourceRequest $request, Ipv4Mac $arpEntry): PortResource|JsonResponse
    {
        $this->authorize('view', $arpEntry);

        return $this->showRelated($request, $arpEntry->port);
    }

    /**
     * A missing port is an empty to-one relationship, JSON:API answers that with null data.
     */
    private function showRelated(ResourceRequest $request, ?Port $port): PortResource|JsonResponse
    {
        if ($port === null) {
            $request->allowIncludes(['device']);

            return response()->json([
                'links' => ['self' => $request->fullUrl()],
                'data' => null,
                'jsonapi' => ['version' => EnforceJsonApi::VERSION],
            ]);
        }

        return $this->show($request, $port);
    }
}
