<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Illuminate\Http\Request;

/**
 * @mixin \App\Models\Device
 */
class DeviceResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'devices';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('displayName', 'display')->sortable()->filterable(),
            Field::attribute('hostname', 'hostname')->sortable()->filterable(),
            Field::attribute('ipAddress', 'ip'),
            Field::attribute('description', 'purpose'),
            Field::attribute('notes', 'notes'),
            Field::attribute('systemName', 'sysName')->sortable()->filterable(),
            Field::attribute('systemDescription', 'sysDescr'),
            Field::attribute('systemContact', 'sysContact'),
            Field::attribute('sysObjectID', 'sysObjectID'),
            Field::boolean('isUp', 'status')->filterable(),
            Field::attribute('statusReason', 'status_reason'),
            Field::attribute('uptime', 'uptime')->sortable(),
            Field::attribute('deviceType', 'type')->sortable()->filterable(),
            Field::attribute('os', 'os')->sortable()->filterable(),
            Field::attribute('osVersion', 'version')->filterable(),
            Field::attribute('osFeatures', 'features')->filterable(),
            Field::attribute('hardware', 'hardware')->filterable(),
            Field::attribute('serialNumber', 'serial'),
            Field::attribute('bgpLocalAs', 'bgpLocalAs'),
            Field::boolean('isMonitored', 'disabled', inverted: true)->filterable(),
            Field::boolean('isIgnored', 'ignore')->filterable(),
            Field::boolean('isStatusIgnored', 'ignore_status'),
            Field::boolean('isAlertingEnabled', 'disable_notify', inverted: true)->filterable(),
            Field::attribute('lastPolledAt', 'last_polled')->sortable(),
            Field::attribute('lastPollDuration', 'last_polled_timetaken'),
            Field::attribute('lastDiscoveredAt', 'last_discovered'),
            Field::attribute('lastDiscoveryDuration', 'last_discovered_timetaken'),
            Field::attribute('createdAt', 'inserted')->sortable(),
        ];
    }

    /**
     * @return array<string, class-string<JsonApiResource>>
     */
    public function toRelationships(Request $request): array
    {
        return [
            'location' => LocationResource::class,
        ];
    }

    /**
     * Ports is a to-many relationship, it has a related link but may not be included.
     *
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            ...parent::toRelationshipLinks($request),
            'ports' => route('api.v1.devices.ports', $this->device_id),
        ];
    }
}
