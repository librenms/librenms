<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\Location;
use Illuminate\Http\Request;

/**
 * @mixin Location
 */
class LocationResource extends JsonApiResource
{
    public static string $model = Location::class;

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
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('devices', DeviceResource::class),
        ];
    }
}
