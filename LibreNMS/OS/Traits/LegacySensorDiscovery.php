<?php

/**
 * LegacySensorDiscovery.php
 *
 * Run the per-OS sensor discovery includes that users may still have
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS\Traits;

use App\Discovery\Sensor as SensorCollector;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Discovery\Yaml\YamlSnmpFetcher;
use LibreNMS\Enum\SensorType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Util\Debug;

/**
 * Deprecated, support will be removed. LibreNMS no longer ships these includes,
 * use YAML sensor discovery or #[DiscoversSensors] methods on the OS class instead.
 */
trait LegacySensorDiscovery
{
    /** @var array<string, mixed>|null */
    private ?array $legacyPreCacheData = null;

    private ?YamlSnmpData $legacyYamlData = null;

    /**
     * The sensors of the classes discovered by legacy includes, in the order they ran before.
     *
     * @param  list<SensorType>  $types
     * @return Collection<int, Sensor>
     *
     * @throws SnmpConnectionException when the device did not answer a walk of the yaml pre-cache data
     */
    protected function discoverLegacySensors(array $types): Collection
    {
        $files = $this->legacySensorFiles($types);
        if (empty($files)) {
            return new Collection;
        }

        foreach ($files as $file) {
            Log::warning("Legacy sensor include $file is deprecated and support will be removed, convert it to YAML or the PHP class of the OS: https://docs.librenms.org/Developing/os/Health-Information/");
        }

        include_once base_path('includes/functions.php');
        include_once base_path('includes/common.php');
        include_once base_path('includes/dbFacile.php');
        include_once base_path('includes/discovery/functions.inc.php');

        $collector = new SensorCollector($this->getDevice());
        app()->instance('sensor-discovery', $collector);
        Debug::disableErrorReporting(); // ignore errors in legacy code

        try {
            $os = $this;
            $device = &$this->getDeviceArray();
            $pre_cache = $this->legacySensorPreCache(true);

            foreach ($files as $file) {
                include $file;
            }
        } finally {
            Debug::enableErrorReporting();
            app()->forgetInstance('sensor-discovery');
        }

        return $collector->getModels()->each(function (Sensor $sensor) use ($collector): void {
            if ($sensor->sensor_class == 'state') {
                $sensor->withStates($collector->getStateTranslations($sensor->sensor_type) ?? []);
            }
        });
    }

    /**
     * Data of the legacy sensor pre-cache include, optionally with the data of all yaml modules
     *
     * @return array<string, mixed>
     *
     * @throws SnmpConnectionException when the device did not answer a walk of the yaml data
     */
    protected function legacySensorPreCache(bool $withYaml = false): array
    {
        $pre_cache = $this->legacyPreCacheData ?? [];
        $file = base_path("includes/discovery/sensors/pre-cache/{$this->getName()}.inc.php");

        if ($this->legacyPreCacheData === null && is_file($file)) {
            Log::warning("Legacy sensor include $file is deprecated and support will be removed, convert it to YAML or the PHP class of the OS: https://docs.librenms.org/Developing/os/Health-Information/");
            $os = $this;
            $device = $this->getDeviceArray();
            Debug::disableErrorReporting();
            try {
                include $file;
            } finally {
                Debug::enableErrorReporting();
            }
        }
        $this->legacyPreCacheData = $pre_cache;

        if ($withYaml) {
            if ($this->legacyYamlData === null) {
                $sections = [];
                foreach ($this->getDiscovery()['modules'] ?? [] as $data) {
                    foreach ($data as $key => $section) {
                        if ($key === 'data') {
                            $sections[] = ['data' => $section];
                        } elseif (isset($section['data'])) {
                            $sections[] = $section;
                        }
                    }
                }

                $this->legacyYamlData = new YamlSnmpFetcher()->fetch($sections);
            }

            $pre_cache += $this->legacyYamlData->toArray();
        }

        return $pre_cache;
    }

    /**
     * The includes of the sensor classes, they only discover sensors of their class
     *
     * @param  list<SensorType>  $types
     * @return list<string>
     */
    private function legacySensorFiles(array $types): array
    {
        $device = $this->getDeviceArray();
        $dir = base_path('includes/discovery/sensors');
        $files = [];

        foreach ($types as $type) {
            if (! empty($device['os_group'])) {
                $files[] = "$dir/$type->value/{$device['os_group']}.inc.php";
            }
            $files[] = "$dir/$type->value/{$device['os']}.inc.php";
        }

        return array_values(array_filter($files, is_file(...)));
    }
}
