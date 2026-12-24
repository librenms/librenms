<?php

/**
 * CveController.php
 *
 * Global listing of known CVEs across all devices the user can access, with
 * the number of accessible devices each affects.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS Contributors
 */

namespace App\Http\Controllers;

use App\Models\Cve;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CveController extends Controller
{
    public function index(Request $request): View
    {
        abort_if(Gate::denies('vulnerability.view'), 403);

        $request->validate(Cve::filterValidationRules());

        return view('cves', [
            'filter' => $request->array('filter'),
            'filterFields' => Cve::filterFieldDefinitions(),
        ]);
    }
}
