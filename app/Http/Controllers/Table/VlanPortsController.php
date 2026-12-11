<?php

namespace App\Http\Controllers\Table;

use App\Models\Port;
use App\Models\Vlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LibreNMS\Util\Url;

/**
 * @extends TableController<Port>
 */
class VlanPortsController extends TableController
{
    // ports without an entry in ports_vlans only report their VLAN in ifVlan
    private const string VLAN = 'COALESCE(ports_vlans.vlan, ports.ifVlan)';

    protected function rules(): array
    {
        return Vlan::filterValidationRules();
    }

    protected function searchFields(Request $request): array
    {
        return [
            'ifName',
            'ifDescr',
            'ifAlias',
        ];
    }

    protected function sortFields(Request $request): array
    {
        return [
            'device' => 'device_id',
            'port' => 'port_id',
            'vlan' => DB::raw(self::VLAN),
            'untagged',
            'state' => 'ports_vlans.state',
            'cost' => 'ports_vlans.cost',
        ];
    }

    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', Vlan::class);

        return Port::with(['device', 'device.location'])
            ->hasAccess($request->user())
            ->leftJoin('ports_vlans', 'ports.port_id', 'ports_vlans.port_id')
            ->where(fn ($query) => $query->whereNotNull('ports_vlans.vlan')->orWhere('ports.ifVlan', '>', 0))
            ->when($request->array('filter'), fn (Builder $query, array $filter) => $query->joinSub(
                Vlan::includingPortVlans($filter)->applyFilters($filter)->select(['vlans.device_id', 'vlans.vlan_vlan'])->distinct(),
                'matching_vlans',
                fn ($join) => $join->on('matching_vlans.device_id', 'ports.device_id')->whereRaw('matching_vlans.vlan_vlan = ' . self::VLAN)
            ))
            ->select([
                'ports.port_id',
                'ports.device_id',
                'ports.ifName',
                'ports.ifIndex',
                'ports.ifDescr',
                'ports.ifAlias',
                'ports.ifVlan',
                'ports.ifAdminStatus',
                'ports.ifOperStatus',
                'ports_vlans.untagged',
                'ports_vlans.state',
                'ports_vlans.cost',
                DB::raw(self::VLAN . ' as vlan'),
                DB::raw('CASE WHEN ports.ifVlan = ' . self::VLAN . " OR ports_vlans.untagged <> 0 THEN 'yes' ELSE 'no' END as untagged"),
            ]);
    }

    protected function search(?string $search, Builder $query, array $fields): Builder
    {
        if ($search) {
            $query->leftJoin('devices', 'ports.device_id', 'devices.device_id');
            $fields = array_merge($fields, ['devices.hostname', 'devices.display', 'devices.sysName']);
        }

        return parent::search($search, $query, $fields);
    }

    /**
     * @param  Port  $model
     * @return array<string, scalar>
     */
    public function formatItem(Model $model): array
    {
        return [
            'device' => Url::deviceLink($model->device),
            'port' => Url::portLink($model, $model->getFullLabel()),
            'vlan' => $model['vlan'],
            // left joined columns
            'untagged' => $model['untagged'],
            'state' => $model['state'],
            'cost' => $model['cost'],
        ];
    }
}
