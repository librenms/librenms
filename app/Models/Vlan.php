<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vlan extends DeviceRelatedModel
{
    use HasFactory, Filterable;
    protected $primaryKey = 'vlan_id';
    protected array $filterable = [
        'device_id',
        'vlan_vlan',
        'vlan_name',
        'device.hostname',
        'device.location_id',
        'device.groups.id',
    ];
    public $timestamps = false;
    protected $fillable = [
        'device_id',
        'vlan_vlan',
        'vlan_domain',
        'vlan_name',
        'vlan_type',
        'vlan_state',
    ];

    /**
     * @return array<array{key: string, label: string, type: string, search?: bool, endpoint?: string}>
     */
    public static function filterFieldDefinitions(): array
    {
        return [
            [
                'key' => 'vlan_name',
                'label' => __('VLAN name'),
                'type' => 'text',
                'search' => true,
            ],
            [
                'key' => 'device.hostname',
                'label' => __('Hostname'),
                'type' => 'text',
            ],
            [
                'key' => 'vlan_vlan',
                'label' => __('VLAN'),
                'type' => 'select',
                'endpoint' => route('ajax.select.vlan'),
            ],
            [
                'key' => 'device.location_id',
                'label' => __('Location'),
                'type' => 'select',
                'endpoint' => route('ajax.select.location'),
            ],
            [
                'key' => 'device_id',
                'label' => __('Device'),
                'type' => 'select',
                'endpoint' => route('ajax.select.device'),
            ],
            [
                'key' => 'device.groups.id',
                'label' => __('device.device_group'),
                'type' => 'select',
                'endpoint' => route('ajax.select.device-group'),
            ],
        ];
    }

    public function filterDeviceHostname(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['device.hostname', 'device.sysName', 'device.display'], $query, $value, $config);
    }

    public function ports(): HasMany
    {
        return $this->hasMany(PortVlan::class, 'vlan', 'vlan_vlan')->where('ports_vlans.device_id', 'ports_vlans.device_id');
    }

    public function getCompositeKey(): string
    {
        return $this->vlan_vlan . '-' . $this->vlan_domain;
    }
}
