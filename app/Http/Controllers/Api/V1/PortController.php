<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\PortResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\Port;

class PortController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(PortResource::class, Port::query());
    }

    public function show(ResourceRequest $request, Port $port): PortResource
    {
        return $request->single(PortResource::class, $port);
    }
}
