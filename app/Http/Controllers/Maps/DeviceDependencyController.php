<?php

/**
 * DependencyController.php
 *
 * Controller for graphing Relationships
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
 * @copyright  2019 Thomas Berberich
 * @author     Thomas Berberich <sourcehhdoctor@gmail.com>
 */

namespace App\Http\Controllers\Maps;

use App\Facades\LibrenmsConfig;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LibreNMS\Util\NetworkMapOptions;

class DeviceDependencyController extends Controller
{
    // Device Dependency Map
    public function dependencyMap(Request $request): View|RedirectResponse
    {
        $this->authorize('viewAny', Device::class);

        if ($request->has('group')) {
            return redirect()->route('maps.devicedependency', ['filter' => ['groups.id' => ['eq' => $request->integer('group')]]]);
        }

        $request->validate(Device::filterValidationRules());
        $filterFields = $this->filterFields($request);

        $data = [
            'page_refresh' => LibrenmsConfig::get('page_refresh', 300),
            'options' => NetworkMapOptions::dependencyMap(),
            'filter' => array_intersect_key($request->array('filter'), array_flip(array_column($filterFields, 'key'))),
            'filterFields' => $filterFields,
            'highlight_style' => [
                'color' => [
                    'highlight' => [
                        'border' => LibrenmsConfig::get('network_map_legend.highlight.border'),
                    ],
                    'border' => LibrenmsConfig::get('network_map_legend.highlight.border'),
                ],
                'borderWidth' => LibrenmsConfig::get('network_map_legend.highlight.borderWidth'),
            ],
        ];

        return view('map.device-dependency', $data);
    }

    /**
     * @return array<array{key: string, label: string, type: string, endpoint?: string, search?: bool}>
     */
    private function filterFields(Request $request): array
    {
        $fields = [
            [
                'key' => 'search',
                'label' => __('Search'),
                'type' => 'text',
                'search' => true,
            ],
        ];

        if ($request->user()->can('viewAny', Location::class)) {
            $fields[] = [
                'key' => 'location_id',
                'label' => __('Location'),
                'type' => 'select',
                'endpoint' => route('ajax.select.location'),
            ];
        }

        if ($request->user()->can('viewAny', DeviceGroup::class)) {
            $fields[] = [
                'key' => 'groups.id',
                'label' => __('device.device_group'),
                'type' => 'select',
                'endpoint' => route('ajax.select.device-group'),
            ];
        }

        return $fields;
    }
}
