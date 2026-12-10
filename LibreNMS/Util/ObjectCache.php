<?php

/**
 * ObjectCache.php
 *
 * -Description-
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
 * @copyright  2019 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Util;

use App\Models\Application;
use App\Models\BgpPeer;
use App\Models\CefSwitching;
use App\Models\Component;
use App\Models\Device;
use App\Models\IsisAdjacency;
use App\Models\Mpls;
use App\Models\OspfInstance;
use App\Models\Ospfv3Instance;
use App\Models\Port;
use App\Models\PrinterSupply;
use App\Models\Pseudowire;
use App\Models\Sensor;
use App\Models\Service;
use App\Models\Vrf;
use App\Models\WirelessSensor;
use Cache;
use Closure;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\WirelessSensorType;

class ObjectCache
{
    private static int $cache_time = 300;

    public static function applications()
    {
        // cache plain arrays, then re-hydrate: models must not be serialized into the cache
        $applications = Cache::remember('ObjectCache:applications_list_v2:' . auth()->id(), self::$cache_time, function () {
            $user = auth()->user(); /** @var \App\Models\User $user */

            return Application::hasAccess($user)
                ->select(['app_type', 'app_state', 'app_instance'])
                ->groupBy('app_type', 'app_state', 'app_instance')
                ->get()
                ->sortBy('show_name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->toArray();
        });

        return Application::hydrate($applications)->groupBy('app_type');
    }

    public static function routing()
    {
        return Cache::remember('ObjectCache:routing_counts:' . auth()->id(), self::$cache_time, function (): array {
            $user = auth()->user(); /** @var \App\Models\User $user */

            return [
                'vrf' => Vrf::hasAccess($user)->count(),
                'mpls' => Mpls::hasAccess($user)->count(),
                'ospf' => OspfInstance::hasAccess($user)->where('ospfAdminStat', 'enabled')->count(),
                'ospfv3' => Ospfv3Instance::hasAccess($user)->where('ospfv3AdminStatus', 'enabled')->count(),
                'isis' => IsisAdjacency::hasAccess($user)->count(),
                'cisco-otv' => Component::hasAccess($user)->where('type', 'Cisco-OTV')->count(),
                'bgp' => BgpPeer::hasAccess($user)->count(),
                'cef' => CefSwitching::hasAccess($user)->count(),
            ];
        });
    }

    public static function sensors()
    {
        return Cache::remember('ObjectCache:sensor_list:' . auth()->id(), self::$cache_time, function () {
            $user = auth()->user(); /** @var \App\Models\User $user */
            $sensor_classes = Sensor::hasAccess($user)->select('sensor_class')->distinct()->orderBy('sensor_class')->get();

            $sensor_menu = [];
            foreach ($sensor_classes as $sensor_model) {
                /** @var Sensor $sensor_model */
                $class = $sensor_model->sensor_class;
                if (in_array($class, ['fanspeed', 'humidity', 'temperature', 'signal'])) {
                    // First group
                    $group = 0;
                } elseif (in_array($class, ['current', 'frequency', 'power', 'voltage', 'power_factor', 'power_consumed'])) {
                    // Second group
                    $group = 1;
                } else {
                    // anything else
                    $group = 2;
                }

                $sensor_menu[$group][] = [
                    'class' => $class,
                    'icon' => SensorType::from($class)->icon(),
                    'descr' => $sensor_model->classDescr(),
                ];
            }

            if (PrinterSupply::hasAccess($user)->exists()) {
                $sensor_menu[3] = [
                    [
                        'class' => 'printer-supply',
                        'icon' => 'print',
                        'descr' => __('sensors.printer-supply.long'),
                    ],
                ];
            }

            ksort($sensor_menu); // ensure menu order

            return $sensor_menu;
        });
    }

    /**
     * @return array<int, array{class: string, icon: string, descr: string}>
     */
    public static function wirelessSensors(): array
    {
        $classes = Cache::remember('ObjectCache:wireless_sensor_list:' . auth()->id(), self::$cache_time, function (): array {
            $user = auth()->user(); /** @var \App\Models\User $user */
            $order = WirelessSensorType::values();

            return WirelessSensor::hasAccess($user)
                ->groupBy('sensor_class')
                ->get(['sensor_class'])
                ->sortBy(static function (WirelessSensor $sensor) use ($order): int {
                    $pos = array_search($sensor->sensor_class->value, $order, true);

                    return $pos === false ? 100 : $pos;
                })
                ->map(static fn (WirelessSensor $sensor): string => $sensor->sensor_class->value)
                ->values()
                ->all();
        });

        return array_map(static fn (string $class): array => [
            'class' => $class,
            'icon' => WirelessSensorType::from($class)->icon(),
            'descr' => __("wireless.$class.short"),
        ], $classes);
    }

    /**
     * @param  int  $device_id  device id of the device to get counts for, 0 means all
     * @param  array  $fields  array of counts to get. Valid options: total, up, down, ignored, shutdown, disabled, deleted, errored, pseudowire
     * @return array
     */
    public static function portCounts($fields = ['total'], $device_id = 0): array
    {
        $userId = auth()->id();

        return self::rememberMany(
            $fields,
            static fn (string $field): string => "ObjectCache:port_{$field}_count:$device_id:$userId",
            static fn (string $field): int => self::computePortCount($field, $device_id),
        );
    }

    private static function computePortCount(string $field, int $device_id): int
    {
        $query = Port::hasAccess(auth()->user())->when($device_id, function ($query) use ($device_id): void {
            $query->where('device_id', $device_id);
        });

        return match ($field) {
            'down' => $query->isDown()->count(),
            'up' => $query->isUp()->count(),
            'ignored' => $query->isIgnored()->count(),
            'shutdown' => $query->isShutdown()->count(),
            'disabled' => $query->isDisabled()->count(),
            'deleted' => $query->isDeleted()->count(),
            'errored' => $query->hasErrors()->count(),
            'pseudowire' => Pseudowire::hasAccess(auth()->user())->count(),
            default => $query->isNotDeleted()->count(),
        };
    }

    /**
     * @param  array  $fields  array of counts to get. Valid options: total, up, down, ignored, disabled
     * @return array
     */
    public static function deviceCounts($fields = ['total']): array
    {
        $userId = auth()->id();

        return self::rememberMany(
            $fields,
            static fn (string $field): string => "ObjectCache:device_{$field}_count:$userId",
            static fn (string $field): int => self::computeDeviceCount($field),
        );
    }

    private static function computeDeviceCount(string $field): int
    {
        $query = Device::hasAccess(auth()->user());

        return match ($field) {
            'down' => $query->isDown()->count(),
            'up' => $query->isUp()->count(),
            'ignored' => $query->isIgnored()->count(),
            'disabled' => $query->isDisabled()->count(),
            'disable_notify' => $query->isDisableNotify()->count(),
            default => $query->count(),
        };
    }

    /**
     * @param  array  $fields  array of counts to get. Valid options: total, ok, warning, critical, ignored, disabled
     * @return array
     */
    public static function serviceCounts($fields = ['total'], $device_id = 0): array
    {
        $userId = auth()->id();

        return self::rememberMany(
            $fields,
            static fn (string $field): string => "ObjectCache:service_{$field}_count:$device_id:$userId",
            static fn (string $field): int => self::computeServiceCount($field, $device_id),
        );
    }

    private static function computeServiceCount(string $field, int $device_id): int
    {
        $query = Service::hasAccess(auth()->user())->when($device_id, function ($query) use ($device_id): void {
            $query->where('device_id', $device_id);
        });

        return match ($field) {
            'ok' => $query->isOk()->count(),
            'warning' => $query->isWarning()->count(),
            'critical' => $query->isCritical()->count(),
            'ignored' => $query->isIgnored()->count(),
            'disabled' => $query->isDisabled()->count(),
            default => $query->count(),
        };
    }

    /**
     * @param  array  $fields  array of counts to get. Valid options: total, ok, critical, disable_notify
     * @return array
     */
    public static function sensorCounts($fields = ['total'], $device_id = 0): array
    {
        $userId = auth()->id();

        return self::rememberMany(
            $fields,
            static fn (string $field): string => "ObjectCache:sensor_{$field}_count:$device_id:$userId",
            static fn (string $field): int => self::computeSensorCount($field, $device_id),
        );
    }

    private static function computeSensorCount(string $field, int $device_id): int
    {
        $query = Sensor::hasAccess(auth()->user())->when($device_id, function ($query) use ($device_id): void {
            $query->where('device_id', $device_id);
        });

        return match ($field) {
            'ok' => $query->count() - $query->isCritical()->count(),
            'critical' => $query->isCritical()->count(),
            'disable_notify' => $query->isDisabled()->count(),
            default => $query->count(),
        };
    }

    /**
     * Fetch multiple cached count fields in a single Cache::many() call, computing and storing any misses.
     *
     * @param  array<int, string>  $fields
     * @param  Closure(string): string  $keyFor
     * @param  Closure(string): int  $compute
     * @return array<string, int>
     */
    private static function rememberMany(array $fields, Closure $keyFor, Closure $compute): array
    {
        if ($fields === []) {
            return [];
        }

        $keyMap = [];
        foreach ($fields as $field) {
            $keyMap[$field] = $keyFor($field);
        }

        $cached = Cache::many(array_values($keyMap));
        $result = [];
        $toPut = [];

        foreach ($keyMap as $field => $key) {
            if (isset($cached[$key])) {
                $result[$field] = $cached[$key];
            } else {
                $value = $compute($field);
                $result[$field] = $value;
                $toPut[$key] = $value;
            }
        }

        if ($toPut !== []) {
            Cache::putMany($toPut, self::$cache_time);
        }

        return $result;
    }
}
