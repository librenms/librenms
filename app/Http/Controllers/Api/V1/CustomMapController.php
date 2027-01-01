<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\CustomMapResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\CustomMap;

class CustomMapController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(CustomMapResource::class, CustomMap::query());
    }

    public function show(ResourceRequest $request, CustomMap $customMap): CustomMapResource
    {
        return $request->single(CustomMapResource::class, $customMap);
    }
}
