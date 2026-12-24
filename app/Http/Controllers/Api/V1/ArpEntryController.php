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
        return $request->collection(ArpEntryResource::class, Ipv4Mac::query());
    }

    public function show(ResourceRequest $request, Ipv4Mac $arpEntry): ArpEntryResource
    {
        return $request->single(ArpEntryResource::class, $arpEntry);
    }
}
