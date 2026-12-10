<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\BgpPeerResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\BgpPeer;
use Illuminate\Http\JsonResponse;

class BgpPeerController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(BgpPeerResource::class, BgpPeer::query());
    }

    public function show(ResourceRequest $request, BgpPeer $bgpPeer): BgpPeerResource
    {
        return $request->single(BgpPeerResource::class, $bgpPeer);
    }

    public function related(ResourceRequest $request, BgpPeer $bgpPeer, string $relationship): JsonApiResource|JsonResponse
    {
        return $request->related(BgpPeerResource::class, $bgpPeer, $relationship);
    }
}
