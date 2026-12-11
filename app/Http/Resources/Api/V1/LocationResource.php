<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\Location
 */
class LocationResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'locations';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'location')->sortable()->filterable(),
            Field::attribute('latitude', 'lat'),
            Field::attribute('longitude', 'lng'),
            Field::boolean('hasFixedCoordinates', 'fixed_coordinates')->filterable(),
            Field::attribute('updatedAt', 'timestamp')->sortable(),
        ];
    }

    /**
     * Devices is a to-many relationship, it has a related link but may not be included.
     *
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            'devices' => route('api.v1.locations.devices', $this->id),
        ];
    }
}
