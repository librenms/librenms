<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\PortsFdb
 */
class FdbEntryResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'fdb-entries';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::mac('macAddress', 'mac_address')->sortable()->filterable(),
            Field::attribute('vlan', 'vlan')->sortable()->filterable(),
            Field::attribute('createdAt', 'created_at')->sortable(),
            Field::attribute('updatedAt', 'updated_at')->sortable(),
        ];
    }

    /**
     * @return array<string, class-string<JsonApiResource>>
     */
    public function toRelationships(Request $request): array
    {
        return [
            'device' => DeviceResource::class,
            'port' => PortResource::class,
        ];
    }
}
