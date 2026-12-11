<?php

namespace App\Http\Controllers\Table;

use App\Models\Vlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LibreNMS\Util\Url;

/**
 * @extends TableController<Vlan>
 */
class VlanDevicesController extends TableController
{
    protected function rules(): array
    {
        return Vlan::filterValidationRules();
    }

    protected function sortFields(Request $request): array
    {
        return [
            'device' => 'device_id',
            'vlan' => 'vlans.vlan_vlan',
            'ports_count',
            'domain' => 'vlans.vlan_domain',
            'name' => 'vlans.vlan_name',
            'type' => 'vlans.vlan_type',
            'state' => 'vlans.vlan_state',
        ];
    }

    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', Vlan::class);

        $filter = $request->array('filter');

        return Vlan::includingPortVlans($filter)
            ->hasAccess($request->user())
            ->with(['device', 'device.location'])
            ->when($filter, fn (Builder $query, array $filter) => $query->applyFilters($filter))
            ->select('vlans.*')
            ->selectSub(
                DB::table('ports')
                    ->selectRaw('count(*)')
                    ->whereColumn('ports.device_id', 'vlans.device_id')
                    ->where(fn ($query) => $query
                        ->whereColumn('ports.ifVlan', 'vlans.vlan_vlan')
                        ->orWhereExists(fn ($exists) => $exists->from('ports_vlans')
                            ->whereColumn('ports_vlans.port_id', 'ports.port_id')
                            ->whereColumn('ports_vlans.vlan', 'vlans.vlan_vlan'))),
                'ports_count'
            );
    }

    /**
     * @param  Vlan  $model
     * @return array<string, scalar>
     */
    public function formatItem(Model $model): array
    {
        return [
            'device' => Url::deviceLink($model->device),
            'vlan' => $model->vlan_vlan,
            'ports_count' => $model->ports_count,
            'domain' => $model->vlan_domain,
            'name' => $model->vlan_name,
            'type' => $model->vlan_type,
            'state' => $model->vlan_state,
        ];
    }
}
