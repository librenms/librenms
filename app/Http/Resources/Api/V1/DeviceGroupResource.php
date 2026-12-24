<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\DeviceGroup;
use Illuminate\Http\Request;

/**
 * @mixin DeviceGroup
 */
class DeviceGroupResource extends JsonApiResource
{
    public static string $model = DeviceGroup::class;

    public function toType(Request $request): string
    {
        return 'device-groups';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'name')->sortable()->filterable(),
            Field::attribute('description', 'desc'),
            Field::attribute('groupType', 'type')->sortable()->filterable(),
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
