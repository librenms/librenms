<?php

namespace App\Http\Resources\Api\V1;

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
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'ipAddress' => $this->ipv4_address,
            'macAddress' => $this->mac_address,
            'contextName' => $this->context_name,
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
            'device' => route('api.v1.arp-entries.device', $this->id),
            'port' => route('api.v1.arp-entries.port', $this->id),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.arp-entries.show', $this->id),
        ];
    }
}
