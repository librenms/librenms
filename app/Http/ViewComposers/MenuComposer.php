<?php

/**
 * Menu.php
 *
 * Builds data for LibreNMS menu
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\ViewComposers;

use App\Facades\LibrenmsConfig;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\BgpPeer;
use App\Models\Bill;
use App\Models\CustomMap;
use App\Models\Dashboard;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Link;
use App\Models\Location;
use App\Models\Mempool;
use App\Models\Notification;
use App\Models\Package;
use App\Models\Port;
use App\Models\PortGroup;
use App\Models\PortsNac;
use App\Models\Processor;
use App\Models\Sensor;
use App\Models\Storage;
use App\Models\UserPref;
use App\Models\Vlan;
use App\Models\Cve;
use App\Models\Vminfo;
use App\Models\WirelessSensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Enum\DeviceType;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Plugins;
use LibreNMS\Util\ObjectCache;
use PluginManager;

class MenuComposer
{
    /**
     * Bind data to the view.
     *
     * @param  View  $view
     * @return void
     */
    public function compose(View $view)
    {
        $vars = [];
        $request = request();
        $user = $request->user();
        $site_style = session('applied_site_style');

        //global Settings
        $vars['is_dashboard'] = $request->routeIs('home') || $request->routeIs('overview');
        $vars['hide_dashboard_editor'] = UserPref::getPref($user, 'hide_dashboard_editor');
        // end global Settings

        //TODO: should be handled via CSS Themes
        $vars['navbar'] = in_array($site_style, ['mono']) ? 'navbar-inverse' : '';

        $vars['project_name'] = LibrenmsConfig::get('project_name', 'LibreNMS');

        //Dashboards
        $vars['dashboards'] = Dashboard::select('dashboard_id', 'dashboard_name')->hasAccess($user)->orderBy('dashboard_name')->get();

        // Device menu
        $vars['device_groups'] = DeviceGroup::hasAccess($user)->orderBy('name')->get(['device_groups.id', 'name', 'desc']);
        $vars['package_count'] = Package::hasAccess($user)->count();

        $deviceTypeIcons = DeviceType::icons();
        $vars['device_types'] = Device::hasAccess($user)
            ->select('type')
            ->distinct()
            ->where('type', '!=', '')
            ->orderBy('type')
            ->pluck('type')
            ->keyBy(fn ($type) => $type)
            ->map(fn ($type) => $deviceTypeIcons[$type] ?? 'angle-double-right');
        $vars['no_devices_added'] = ! Device::hasAccess($user)->exists();

        $vars['locations'] = (LibrenmsConfig::get('show_locations') && LibrenmsConfig::get('show_locations_dropdown')) ?
            Location::hasAccess($user)->where('location', '!=', '')->orderBy('location')->get(['location', 'id']) :
            new Collection();
        $vars['show_vmwinfo'] = $user->can('viewAny', \App\Models\Vminfo::class) && Vminfo::hasAccess($user)->exists();
        $vars['show_vulnerabilities'] = $user->can('vulnerability.view')
            && Cve::query()->whereHas('devices', fn ($query) => $query->hasAccess($user))->exists();
        $vars['show_device_extra_divider'] = $vars['show_vmwinfo']
            || $user->can('viewAny', \App\Models\DeviceGroup::class)
            || $user->can('device.update');

        //Maps
        $vars['links'] = Link::exists();
        $vars['device_dependencies'] = \DB::table('device_relationships')->exists();
        $vars['device_group_dependencies'] = $vars['device_groups']->isNotEmpty() && \DB::table('device_group_device')->exists();

        $vars['custommaps_groups'] = CustomMap::select(['custom_map_id', 'name', 'menu_group'])
            ->hasAccess($user)->orderBy('name')->get()
            ->groupBy('menu_group')->sortKeys();
        $vars['custommaps'] = $vars['custommaps_groups']->pull('', new Collection);
        if ($vars['custommaps']->count() >= 20) {
            $vars['custommaps_groups']->prepend($vars['custommaps'], __('Custom Maps'));
            $vars['custommaps'] = new Collection;
        }

        // Service menu
        if (LibrenmsConfig::get('show_services')) {
            $vars['service_counts'] = ObjectCache::serviceCounts(['warning', 'critical']);
        }

        // Port menu
        $vars['show_ports_menu'] = Gate::allows('viewAny', Port::class)
            || Gate::allows('viewAny', Vlan::class)
            || Gate::allows('viewAny', Bill::class);
        $vars['port_counts'] = ObjectCache::portCounts(['errored', 'ignored', 'deleted', 'shutdown', 'down']);
        $vars['port_counts']['pseudowire'] = LibrenmsConfig::get('enable_pseudowires') ? ObjectCache::portCounts(['pseudowire'])['pseudowire'] : 0;

        $vars['port_counts']['alerted'] = 0; // not actually supported on old...

        $custom_descr = [];
        foreach ((array) LibrenmsConfig::get('custom_descr', []) as $descr) {
            $custom_descr_name = is_array($descr) ? $descr[0] : $descr;
            if (empty($custom_descr_name)) {
                continue;
            }
            $custom_descr[] = ['name' => $custom_descr_name,
                'icon' => is_array($descr) ? $descr[1] : 'fa-connectdevelop',
            ];
        }
        $vars['custom_port_descr'] = collect($custom_descr)->filter();
        $vars['port_groups_exist'] = LibrenmsConfig::get('int_customers') ||
            LibrenmsConfig::get('int_transit') ||
            LibrenmsConfig::get('int_peering') ||
            LibrenmsConfig::get('int_core') ||
            LibrenmsConfig::get('int_l2tp') ||
            $vars['custom_port_descr']->isNotEmpty();

        $vars['port_groups'] = PortGroup::hasAccess($user)->orderBy('name')->get(['port_groups.id', 'name', 'desc']);

        $vars['port_nac'] = PortsNac::hasAccess($user)->exists();

        // Sensor menu
        $vars['show_health_menu'] = Gate::allows('viewAny', Sensor::class)
        || Gate::allows('viewAny', Mempool::class)
        || Gate::allows('viewAny', Processor::class)
        || Gate::allows('viewAny', Storage::class);
        $vars['sensor_menu'] = ObjectCache::sensors();

        // Wireless menu
        $wireless_menu_order = WirelessSensorType::values();
        $vars['wireless_menu'] = WirelessSensor::hasAccess($user)
            ->groupBy('sensor_class')
            ->get(['sensor_class'])
            ->sortBy(function ($wireless_sensor) use ($wireless_menu_order) {
                $pos = array_search($wireless_sensor->sensor_class->value, $wireless_menu_order);

                return $pos === false ? 100 : $pos; // unknown at bottom
            });

        // Application menu
        $vars['app_menu'] = ObjectCache::applications();

        // Routing menu
        // FIXME queries use relationships to user
        $routing_menu = [];
        if (Gate::any(['routing.view', 'routing.viewAll', 'routing.update'])) {
            $routing_count = ObjectCache::routing();

            if ($routing_count['vrf']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.vrf'),
                        'icon' => 'arrows',
                        'text' => 'VRFs',
                    ],
                ];
            }

            if ($routing_count['mpls']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.mpls'),
                        'icon' => 'tag',
                        'text' => 'MPLS',
                    ],
                ];
            }

            if ($routing_count['ospf']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.ospf'),
                        'icon' => 'circle-o-notch fa-rotate-180',
                        'text' => 'OSPF Devices',
                    ],
                ];
            }

            if ($routing_count['ospfv3']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.ospfv3'),
                        'icon' => 'circle-o-notch fa-rotate-180',
                        'text' => 'OSPFv3 Devices',
                    ],
                ];
            }

            if ($routing_count['isis']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.isis'),
                        'icon' => 'arrows-alt',
                        'text' => 'ISIS Adjacencies',
                    ],
                ];
            }

            if ($routing_count['cisco-otv']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.cisco-otv'),
                        'icon' => 'exchange',
                        'text' => 'Cisco OTV',
                    ],
                ];
            }

            if ($routing_count['bgp']) {
                $vars['show_peeringdb'] = LibrenmsConfig::get('peeringdb.enabled', false);
                $vars['bgp_alerts'] = BgpPeer::hasAccess($user)->inAlarm()->count();
                $routing_menu[] = [
                    [
                        'url' => route('routing.bgp'),
                        'icon' => 'circle-o',
                        'text' => 'BGP All Sessions',
                    ],
                    [
                        'url' => route('routing.bgp', ['type' => 'external']),
                        'icon' => 'external-link',
                        'text' => 'BGP External',
                    ],
                    [
                        'url' => route('routing.bgp', ['type' => 'internal']),
                        'icon' => 'external-link fa-rotate-180',
                        'text' => 'BGP Internal',
                    ],
                ];
            } else {
                $vars['show_peeringdb'] = false;
                $vars['bgp_alerts'] = [];
            }

            if ($routing_count['cef']) {
                $routing_menu[] = [
                    [
                        'url' => route('routing.cef'),
                        'icon' => 'exchange',
                        'text' => 'Cisco CEF',
                    ],
                ];
            }
        }
        $vars['routing_menu'] = $routing_menu;

        // Alert menu
        $alert_counts = $user->can('viewAny', Alert::class) ? AlertRule::selectRaw('severity, COUNT(*) as count')
            ->isActive()
            ->when($user->cannot('viewAll', Alert::class), fn ($query) => $query
                ->whereIn('alerts.device_id', Device::hasAccess($user)->select('devices.device_id')))
            ->leftJoin('devices', 'alerts.device_id', '=', 'devices.device_id')
            ->where('devices.disabled', '=', '0')
            ->where('devices.ignore', '=', '0')
            ->groupBy('severity')
            ->pluck('count', 'severity') : collect();
        $vars['alert_count'] = $alert_counts->sum();

        if ($alert_counts->has('critical')) {
            $vars['alert_menu_class'] = 'danger';
        } elseif ($alert_counts->has('warning')) {
            $vars['alert_menu_class'] = 'warning';
        } else {
            $vars['alert_menu_class'] = 'success';
        }
        $vars['show_alert_divider'] = $user->can('viewAny', \App\Models\AlertRule::class)
            || $user->can('viewAny', \App\Models\AlertSchedule::class)
            || $user->can('viewAny', \App\Models\AlertTemplate::class)
            || $user->can('viewAny', \App\Models\AlertTransport::class);

        // User menu
        $vars['notification_count'] = Notification::isSticky()
            ->orWhere(function ($query) use ($user): void {
                $query->isUnread($user);
            })->count();

        // Poller Settings
        $vars['poller_clusters'] = \App\Models\PollerCluster::exists();

        // Plugins
        $vars['has_v1_plugins'] = Plugins::count() != 0;
        $vars['v1_plugin_menu'] = Plugins::call('menu');
        $vars['has_v2_plugins'] = PluginManager::hasHooks(MenuEntryHook::class);
        $vars['menu_hooks'] = PluginManager::call(MenuEntryHook::class);

        $vars['browser_push'] = $user->hasBrowserPushTransport();

        $view->with($vars);
    }
}
