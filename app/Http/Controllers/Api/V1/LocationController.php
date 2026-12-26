<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\LocationResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Location;

class LocationController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(LocationResource::class, Location::query());
    }

    public function show(ResourceRequest $request, Location $location): LocationResource
    {
        return $request->single(LocationResource::class, $location);
    }
}
