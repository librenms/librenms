<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\DeviceGroup
 */
class DeviceGroupResource extends JsonApiResource
{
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
     * Devices is a to-many relationship, it has a related link but may not be included.
     *
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            'devices' => route('api.v1.device-groups.devices', $this->id),
        ];
    }
}
