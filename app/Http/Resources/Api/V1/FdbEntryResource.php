<?php

namespace App\Http\Resources\Api\V1;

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
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'macAddress' => $this->mac_address,
            'vlan' => $this->vlan,
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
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

    /**
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            'device' => route('api.v1.fdb-entries.device', $this->ports_fdb_id),
            'port' => route('api.v1.fdb-entries.port', $this->ports_fdb_id),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.fdb-entries.show', $this->ports_fdb_id),
        ];
    }
}
