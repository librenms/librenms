<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\Ipv4Mac;
use Illuminate\Http\Request;

/**
 * @mixin Ipv4Mac
 */
class ArpEntryResource extends JsonApiResource
{
    public static string $model = Ipv4Mac::class;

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
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toOne('device', DeviceResource::class)->required(),
            Relationship::toOne('port', PortResource::class),
        ];
    }
}
