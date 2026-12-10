<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\FdbEntryResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\PortsFdb;
use Illuminate\Http\JsonResponse;

class FdbEntryController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(FdbEntryResource::class, PortsFdb::query());
    }

    public function show(ResourceRequest $request, PortsFdb $fdbEntry): FdbEntryResource
    {
        return $request->single(FdbEntryResource::class, $fdbEntry);
    }

    public function related(ResourceRequest $request, PortsFdb $fdbEntry, string $relationship): JsonApiResource|JsonResponse
    {
        return $request->related(FdbEntryResource::class, $fdbEntry, $relationship);
    }
}
