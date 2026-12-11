<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class Vlan extends DeviceRelatedModel
{
    use HasFactory, Filterable;
    protected $primaryKey = 'vlan_id';
    protected array $filterable = [
        'device_id',
        'vlan_vlan',
        'vlan_name',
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
                'key' => 'vlan_vlan',
                'label' => __('VLAN'),
                'type' => 'select',
                'endpoint' => route('ajax.select.vlan'),
            ],
            [
                'key' => 'device.groups.id',
                'label' => __('device.device_group'),
                'type' => 'select',
                'endpoint' => route('ajax.select.device-group'),
            ],
            [
                'key' => 'device_id',
                'label' => __('Device'),
                'type' => 'select',
                'endpoint' => route('ajax.select.device'),
            ],
        ];
    }

    /**
     * Also include the VLANs that are only reported by the ifVlan of a port,
     * for devices without a vlans entry for it. The result is a table named vlans,
     * so hasAccess() and applyFilters() work as usual.
     *
     * @param  Builder<Vlan>  $query
     * @param  array<string, array<string, mixed>>  $filter  the filter that is applied to the query afterwards
     */
    protected function scopeIncludingPortVlans(Builder $query, array $filter = []): void
    {
        $columns = ['vlan_id', 'device_id', 'vlan_vlan', 'vlan_domain', 'vlan_name', 'vlan_type', 'vlan_state'];

        $fromPorts = Port::query()
            ->applyFilters(Arr::only($filter, ['device_id', 'device.groups.id']))
            ->where('ports.ifVlan', '>', 0)
            ->whereNotExists(fn ($exists) => $exists->from('vlans')
                ->whereColumn('vlans.device_id', 'ports.device_id')
                ->whereColumn('vlans.vlan_vlan', 'ports.ifVlan'))
            ->select([
                DB::raw('NULL as vlan_id'),
                'ports.device_id',
                'ports.ifVlan as vlan_vlan',
                DB::raw('NULL as vlan_domain'),
                DB::raw('NULL as vlan_name'),
                DB::raw('NULL as vlan_type'),
                DB::raw('NULL as vlan_state'),
            ])
            ->distinct();

        $fromVlans = static::query()
            ->applyFilters($filter)
            ->select(array_map(fn ($column) => "vlans.$column", $columns));

        $query->fromSub($fromVlans->toBase()->unionAll($fromPorts->toBase()), 'vlans');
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
