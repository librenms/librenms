<?php

namespace App\Http\Controllers;

use App\Models\Vlan;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class VlansController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Vlan::class);

        $request->validate(Vlan::filterValidationRules());

        return view('vlans.index', [
            'filterFields' => Vlan::filterFieldDefinitions(),
            'filter' => $request->array('filter'),
        ]);
    }
}
