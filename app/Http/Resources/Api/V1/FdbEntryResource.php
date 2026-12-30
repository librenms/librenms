<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\PortsFdb;
use Illuminate\Http\Request;

/**
 * @mixin PortsFdb
 */
class FdbEntryResource extends JsonApiResource
{
    public static string $model = PortsFdb::class;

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
