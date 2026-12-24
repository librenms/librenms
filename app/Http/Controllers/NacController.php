<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PortsNac;

class NacController extends Controller
{
    public function index(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $this->authorize('viewAny', PortsNac::class);

        return view('nac');
    }
}
