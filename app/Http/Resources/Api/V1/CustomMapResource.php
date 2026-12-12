<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\CustomMap;
use Illuminate\Http\Request;

/**
 * @mixin CustomMap
 */
class CustomMapResource extends JsonApiResource
{
    public static string $model = CustomMap::class;

    public function toType(Request $request): string
    {
        return 'custom-maps';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'name')->sortable()->filterable(),
            Field::attribute('menuGroup', 'menu_group')->sortable()->filterable(),
            Field::attribute('width', 'width'),
            Field::attribute('height', 'height'),
            Field::attribute('nodeAlign', 'node_align'),
            Field::boolean('reverseArrows', 'reverse_arrows'),
            Field::attribute('edgeSeparation', 'edge_separation'),
            Field::computed('legend', fn (): array => [
                'x' => $this->legend_x,
                'y' => $this->legend_y,
                'steps' => $this->legend_steps,
                'fontSize' => $this->legend_font_size,
                'hideInvalid' => (bool) $this->legend_hide_invalid,
                'hideOverspeed' => (bool) $this->legend_hide_overspeed,
                'colours' => $this->legend_colours,
            ]),
            Field::computed('background', fn (): array => [
                'type' => $this->background_type,
                'data' => $this->background_data,
            ]),
            Field::attribute('createdAt', 'created_at')->sortable(),
            Field::attribute('updatedAt', 'updated_at')->sortable(),
        ];
    }
}
