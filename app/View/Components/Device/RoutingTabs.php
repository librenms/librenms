<?php

/**
 * RoutingTabs.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\View\Components\Device;

use App\Models\Device;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Component as BladeComponent;

class RoutingTabs extends BladeComponent
{
    /** @var array<string, string> */
    private const array RELATIONS = [
        'bgp' => 'bgppeers',
        'ospf' => 'ospfInstances',
        'ospfv3' => 'ospfv3Instances',
        'isis' => 'isisAdjacencies',
        'vrf' => 'vrfs',
        'cef' => 'cefSwitching',
        'mpls' => 'mplsServices',
        'cisco-otv' => 'cisco_otv',
        'ipsec-tunnels' => 'ipsecTunnels',
        'routes' => 'routes',
    ];

    /**
     * @var array<string, array{text: string, link: string}>
     */
    public array $tabs = [];

    public function __construct(
        public readonly Device $device,
        public readonly ?string $tab = null,
    ) {
        $routingTabs = self::getRoutingTabs($this->device);
        $tabLabels = self::getTabLabels();

        foreach ($routingTabs as $type => $typeCount) {
            $routeName = 'device.routing.' . $type;
            $this->tabs[$type] = [
                'text' => ($tabLabels[$type] ?? ucfirst($type)) . ' (' . $typeCount . ')',
                'link' => Route::has($routeName) ? route($routeName, $this->device) : '#',
            ];
        }
    }

    /**
     * @return array<string, int>
     */
    public static function getRoutingTabs(Device $device): array
    {
        if (Gate::none(['routing.view', 'routing.viewAll']) || ! $device->exists) {
            return [];
        }

        $attributes = $device->getAttributes();
        $missing = [];

        foreach (self::RELATIONS as $type => $relation) {
            $attr = Str::snake($relation) . '_count';
            if (array_key_exists($attr, $attributes)) {
                continue;
            }

            if ($type === 'cisco-otv') {
                $missing['components as cisco_otv_count'] = static fn (Builder $query) => $query->where('type', 'Cisco-OTV');
            } else {
                $missing[] = $relation;
            }
        }

        if ($missing !== []) {
            $device->loadCount($missing);
        }

        $counts = [];
        foreach (self::RELATIONS as $type => $relation) {
            $count = (int) $device->getAttribute(Str::snake($relation) . '_count');
            if ($count > 0) {
                $counts[$type] = $count;
            }
        }

        return $counts;
    }

    public static function hasAny(Device $device): bool
    {
        return self::firstTab($device) !== null;
    }

    public static function firstTab(Device $device): ?string
    {
        if (Gate::none(['routing.view', 'routing.viewAll']) || ! $device->exists) {
            return null;
        }

        $attributes = $device->getAttributes();
        $missing = [];

        foreach (self::RELATIONS as $type => $relation) {
            $snake = Str::snake($relation);
            if (array_key_exists("{$snake}_exists", $attributes) || array_key_exists("{$snake}_count", $attributes)) {
                continue;
            }

            if ($type === 'cisco-otv') {
                $missing['components as cisco_otv_exists'] = static fn (Builder $query) => $query->where('type', 'Cisco-OTV');
            } else {
                $missing[] = $relation;
            }
        }

        if ($missing !== []) {
            $device->loadExists($missing);
        }

        foreach (self::RELATIONS as $type => $relation) {
            $snake = Str::snake($relation);
            if ((bool) $device->getAttribute("{$snake}_exists") || (int) $device->getAttribute("{$snake}_count") > 0) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public static function getTabLabels(): array
    {
        return [
            'ipsec-tunnels' => __('IPSEC Tunnels'),
            'bgp' => __('BGP'),
            'cef' => __('CEF'),
            'ospf' => __('OSPF'),
            'ospfv3' => __('OSPFv3'),
            'isis' => __('ISIS'),
            'vrf' => __('VRFs'),
            'routes' => __('Routing Table'),
            'cisco-otv' => __('OTV'),
            'mpls' => __('MPLS'),
        ];
    }

    public function render(): View|Closure|string
    {
        return view('components.device.routing-tabs');
    }
}
