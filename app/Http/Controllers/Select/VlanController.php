<?php

namespace App\Http\Controllers\Select;

use App\Models\Vlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * @extends SelectController<Vlan>
 */
class VlanController extends SelectController
{
    protected ?string $idField = 'vlan_vlan';

    /**
     * @return list<string>
     */
    protected function searchFields(Request $request): array
    {
        return ['vlan_vlan'];
    }

    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', Vlan::class);

        return Vlan::hasAccess($request->user())
            ->where('vlan_vlan', '>', 0)
            ->select('vlan_vlan')
            ->distinct()
            ->orderBy('vlan_vlan');
    }
}
