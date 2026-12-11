<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\Port;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * @mixin \App\Models\Port
 */
class PortResource extends JsonApiResource
{
    public static string $model = Port::class;

    public function toType(Request $request): string
    {
        return 'ports';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::computed('displayName', $this->getLabel(...)),
            Field::attribute('name', 'ifName')->sortable()->filterable(),
            Field::attribute('description', 'ifAlias')->sortable()->filterable(),
            Field::attribute('ifIndex', 'ifIndex')->sortable()->filterable(),
            Field::attribute('ifDescr', 'ifDescr')->sortable()->filterable(),
            Field::attribute('interfaceType', 'ifType')->sortable()->filterable(),
            Field::attribute('administrativeStatus', 'ifAdminStatus')->sortable()->filterable(),
            Field::attribute('operationalStatus', 'ifOperStatus')->sortable()->filterable(),
            Field::attribute('speed', 'ifSpeed')->sortable()->filterable(),
            Field::attribute('duplex', 'ifDuplex')->filterable(),
            Field::attribute('mtu', 'ifMtu')->filterable(),
            Field::mac('macAddress', 'ifPhysAddress')->filterable(),
            Field::attribute('untaggedVlan', 'ifVlan')->filterable(),
            Field::attribute('trunkEncapsulation', 'ifTrunk'),
            Field::boolean('isPollingEnabled', 'disabled', inverted: true)->filterable(),
            Field::boolean('isIgnored', 'ignore')->filterable(),
            Field::boolean('isDeleted', 'deleted')->filterable(),
            Field::computed('lastPolledAt', fn (): ?Carbon => $this->poll_time ? Carbon::createFromTimestampUTC($this->poll_time) : null),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toOne('device', DeviceResource::class)->required(),
        ];
    }
}
