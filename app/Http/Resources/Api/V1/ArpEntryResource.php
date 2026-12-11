<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\Ipv4Mac
 */
class ArpEntryResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'arp-entries';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('ipAddress', 'ipv4_address')->sortable()->filterable(),
            Field::mac('macAddress', 'mac_address')->sortable()->filterable(),
            Field::attribute('vrfName', 'context_name')->sortable()->filterable(),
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
