<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;

/**
 * @mixin \App\Models\CustomMap
 */
class CustomMapResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'custom-maps';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'menuGroup' => $this->menu_group,
            'width' => $this->width,
            'height' => $this->height,
            'nodeAlign' => $this->node_align,
            'reverseArrows' => (bool) $this->reverse_arrows,
            'edgeSeparation' => $this->edge_separation,
            'legend' => [
                'x' => $this->legend_x,
                'y' => $this->legend_y,
                'steps' => $this->legend_steps,
                'fontSize' => $this->legend_font_size,
                'hideInvalid' => (bool) $this->legend_hide_invalid,
                'hideOverspeed' => (bool) $this->legend_hide_overspeed,
                'colours' => $this->legend_colours,
            ],
            'background' => [
                'type' => $this->background_type,
                'data' => $this->background_data,
            ],
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.custom-maps.show', $this->custom_map_id),
        ];
    }
}
