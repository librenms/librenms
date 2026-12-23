<?php

namespace App\Http\Controllers\Api\V1;

use App\Facades\LibrenmsConfig;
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
        return $request->collection(CustomMapResource::class, CustomMap::query());
    }

    public function show(ResourceRequest $request, CustomMap $customMap): CustomMapResource
    {
        return $request->single(CustomMapResource::class, $customMap);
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

        // the web editor expects these, an empty map config crashes it on open
        $map->options = [
            'interaction' => ['dragNodes' => false, 'dragView' => true, 'zoomView' => true],
            'manipulation' => ['enabled' => false],
            'physics' => ['enabled' => false],
        ];
        $map->newnodeconfig = [
            'borderWidth' => 1,
            'color' => [
                'border' => LibrenmsConfig::get('custom_map.node_border', '#2B7CE9'),
                'background' => LibrenmsConfig::get('custom_map.node_background', '#D2E5FF'),
            ],
            'font' => [
                'color' => LibrenmsConfig::get('custom_map.node_font_color', '#343434'),
                'size' => LibrenmsConfig::get('custom_map.node_font_size', 14),
                'face' => LibrenmsConfig::get('custom_map.node_font_face', 'arial'),
            ],
            'icon' => [],
            'label' => true,
            'shape' => LibrenmsConfig::get('custom_map.node_type', 'box'),
            'size' => LibrenmsConfig::get('custom_map.node_size', 25),
        ];
        $map->newedgeconfig = [
            'arrows' => ['to' => ['enabled' => true]],
            'smooth' => ['type' => 'dynamic'],
            'font' => [
                'color' => LibrenmsConfig::get('custom_map.edge_font_color', '#343434'),
                'size' => LibrenmsConfig::get('custom_map.edge_font_size', 12),
                'face' => LibrenmsConfig::get('custom_map.edge_font_face', 'arial'),
                'align' => LibrenmsConfig::get('custom_map.edge_font_align', 'horizontal'),
            ],
            'label' => true,
        ];
        $map->save();

        return new CustomMapResource($map)
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.custom-maps.show', $map->custom_map_id));
    }
}
