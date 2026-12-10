<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\BgpPeer
 */
class BgpPeerResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'bgp-peers';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('identifier', 'bgpPeerIdentifier')->sortable()->filterable(),
            Field::attribute('remoteAddress', 'bgpPeerRemoteAddr')->sortable()->filterable(),
            Field::attribute('remoteAs', 'bgpPeerRemoteAs')->sortable()->filterable(),
            Field::attribute('remoteAsName', 'astext'),
            Field::attribute('localAddress', 'bgpLocalAddr'),
            Field::attribute('description', 'bgpPeerDescr'),
            Field::attribute('vrfName', 'context_name')->sortable()->filterable(),
            Field::attribute('state', 'bgpPeerState')->sortable()->filterable(),
            Field::attribute('adminStatus', 'bgpPeerAdminStatus')->sortable()->filterable(),
            Field::attribute('establishedTime', 'bgpPeerFsmEstablishedTime'),
            Field::attribute('lastErrorCode', 'bgpPeerLastErrorCode'),
            Field::attribute('lastErrorSubcode', 'bgpPeerLastErrorSubCode'),
            Field::attribute('lastErrorText', 'bgpPeerLastErrorText'),
            Field::attribute('inUpdates', 'bgpPeerInUpdates'),
            Field::attribute('outUpdates', 'bgpPeerOutUpdates'),
            Field::attribute('inTotalMessages', 'bgpPeerInTotalMessages'),
            Field::attribute('outTotalMessages', 'bgpPeerOutTotalMessages'),
            Field::attribute('inUpdateElapsedTime', 'bgpPeerInUpdateElapsedTime'),
        ];
    }

    /**
     * @return array<string, class-string<JsonApiResource>>
     */
    public function toRelationships(Request $request): array
    {
        return [
            'device' => DeviceResource::class,
        ];
    }
}
