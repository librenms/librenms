<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\CustomMapResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\CustomMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomMapController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        $this->authorize('viewAny', CustomMap::class);
        $request->allowIncludes([]);

        return CustomMapResource::collection($request->paginate(
            CustomMap::query()->hasAccess($request->user()),
            sorts: [
                'name' => 'name',
                'menuGroup' => 'menu_group',
                'createdAt' => 'created_at',
            ],
            filters: [
                'name' => 'name',
                'menuGroup' => 'menu_group',
            ],
        ));
    }

    public function show(ResourceRequest $request, CustomMap $customMap): CustomMapResource
    {
        $this->authorize('view', $customMap);
        $request->allowIncludes([]);

        return new CustomMapResource($customMap);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', CustomMap::class);

        $attributes = $request->validate([
            'data.attributes.name' => ['required', 'string', 'max:100'],
            'data.attributes.menuGroup' => ['nullable', 'string', 'max:100'],
            'data.attributes.width' => ['required', 'string', 'regex:/^\d+(px|%)$/'],
            'data.attributes.height' => ['required', 'string', 'regex:/^\d+(px|%)$/'],
        ])['data']['attributes'];

        $map = new CustomMap;
        $map->name = $attributes['name'];
        $map->menu_group = $attributes['menuGroup'] ?? null;
        $map->width = $attributes['width'];
        $map->height = $attributes['height'];
        $map->node_align = 0;
        $map->newnodeconfig = [];
        $map->newedgeconfig = [];
        $map->save();

        return (new CustomMapResource($map))
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.custom-maps.show', $map->custom_map_id));
    }
}
