<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\IsisAdjacencyResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\IsisAdjacency;
use Illuminate\Http\JsonResponse;

class IsisAdjacencyController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(IsisAdjacencyResource::class, IsisAdjacency::query());
    }

    public function show(ResourceRequest $request, IsisAdjacency $isisAdjacency): IsisAdjacencyResource
    {
        return $request->single(IsisAdjacencyResource::class, $isisAdjacency);
    }

    public function related(ResourceRequest $request, IsisAdjacency $isisAdjacency, string $relationship): JsonApiResource|JsonResponse
    {
        return $request->related(IsisAdjacencyResource::class, $isisAdjacency, $relationship);
    }
}
