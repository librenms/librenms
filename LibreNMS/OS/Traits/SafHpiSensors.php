<?php

/**
 * SafHpiSensors.php
 *
 * Sensors of the SA Forum Hardware Platform Interface (HPI) SNMP agent, HPI-B0101-MIB.
 * ATCA shelf managers run it next to Net-SNMP. It reports the shelf hardware:
 * blade, RTM and shelf manager temperatures, -48V feeds and rails, fan speeds,
 * feed failure, overcurrent, self test and redundancy.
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
 */

namespace LibreNMS\OS\Traits;

use App\Models\Sensor;
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

trait SafHpiSensors
{
    /**
     * HPI-B0101-MIB threshold sensors (temperature, voltage, current, fan speed),
     * redundancy, predictive failure, limit and performance state sensors.
     * The MIB is not loaded, the agent answers numeric OIDs and some of its tables are out of order.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('saf-hpi', SensorType::Current, SensorType::Fanspeed, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    public function discoverSafHpiSensors(): Collection
    {
        $sensors = new Collection;
        $base = '.1.3.6.1.4.1.18568.2.1.1'; // HPI-B0101-MIB::hpiB0101

        // saHpiHpiVersion, one get keeps the walks off agents without HPI
        if (! SnmpQuery::numeric()->get("$base.1.1.0")->throwIfConnectionError()->isValid()) {
            return $sensors;
        }

        // saHpiSensorTable, indexed by domain, resource, instance and sensor number
        $table = $this->walkSafHpiColumns("$base.4.9.2.1", [2 => 'type', 3 => 'category', 9 => 'units', 16 => 'rdr']);
        if (empty($table)) {
            return $sensors;
        }

        // saHpiRdrTable, for the sensor names and where they are in the shelf
        // without it every sensor would be renamed, so a timeout fails discovery
        $rdrs = $this->walkSafHpiColumns("$base.4.2.1", [4 => 'entity', 10 => 'name']);
        // saHpiCurrentSensorStateTable, indexed by domain, resource and sensor number
        $states = $this->walkSafHpiColumns("$base.4.9.3.1", [3 => 'value', 4 => 'event']);
        // threshold tables, same index as saHpiSensorTable
        // a partial walk would put a fallback limit in place of a missing one, so a timeout fails discovery
        // the IsReadable column (2) says whether the value column (4) holds a real threshold
        $limits = $this->walkSafHpiColumns("$base.4.9", [
            '9.1.2' => 'lowCriticalReadable', '10.1.2' => 'lowMajorReadable', '11.1.2' => 'lowMinorReadable',
            '12.1.2' => 'upCriticalReadable', '13.1.2' => 'upMajorReadable', '14.1.2' => 'upMinorReadable',
            '9.1.4' => 'lowCritical', '10.1.4' => 'lowMajor', '11.1.4' => 'lowMinor',
            '12.1.4' => 'upCritical', '13.1.4' => 'upMajor', '14.1.4' => 'upMinor',
        ]);

        // saHpiSensorType => class and the saHpiSensorBaseUnits it must have, the MIB enums are the HPI values plus one
        $numeric = [
            2 => [SensorType::Temperature, 2], // degrees C
            3 => [SensorType::Voltage, 5], // volts
            4 => [SensorType::Current, 6], // amps
            5 => [SensorType::Fanspeed, 19], // RPM
        ];

        foreach ($table as $index => $row) {
            $parts = explode('.', (string) $index);
            if (count($parts) !== 4) {
                continue;
            }

            $stateIndex = "$parts[0].$parts[1].$parts[3]";
            $state = $states[$stateIndex] ?? [];
            $rdr = preg_match('/4\.2\.1\.\d+\.([\d.]+)$/', $row['rdr'] ?? '', $matches) ? ($rdrs[$matches[1]] ?? []) : [];
            $location = $this->safHpiLocation($rdr['entity'] ?? '');
            $descr = trim($location . ' ' . ($rdr['name'] ?? "Sensor $parts[3]"));
            $category = (int) ($row['category'] ?? 0);
            $type = (int) ($row['type'] ?? 0);

            // category 2 is threshold, a reading with limits
            if ($category === 2 && isset($numeric[$type]) && $numeric[$type][1] == ($row['units'] ?? null)) {
                $value = $state['value'] ?? '';
                if (! is_numeric($value)) {
                    continue;
                }

                $class = $numeric[$type][0];
                // empty memory slots read 0 degrees
                if ($class === SensorType::Temperature && (float) $value === 0.0) {
                    continue;
                }

                $limit = $limits[$index] ?? [];
                $high = $this->safHpiLimit($limit, 'upMajor', 'upCritical');
                $low = $this->safHpiLimit($limit, 'lowMajor', 'lowCritical');
                // fans without readable thresholds get wide limits, guessed ones alarm on normal speed changes
                if ($class === SensorType::Fanspeed && $high === null && $low === null) {
                    $high = 100000;
                    $low = 1;
                }

                $sensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => $class->value,
                    'sensor_oid' => "$base.4.9.3.1.3.$stateIndex",
                    'sensor_index' => $stateIndex,
                    'sensor_type' => 'saf-hpi',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 1,
                    'sensor_multiplier' => 1,
                    'sensor_current' => (float) $value,
                    'sensor_limit' => $high,
                    'sensor_limit_warn' => $this->safHpiLimit($limit, 'upMinor'),
                    'sensor_limit_low' => $low,
                    'sensor_limit_low_warn' => $this->safHpiLimit($limit, 'lowMinor'),
                    'group' => $location ?: 'Shelf',
                    'rrd_type' => 'GAUGE',
                ]));

                continue;
            }

            // event states of the redundancy (12), predictive failure (5), limit (6) and performance (7) categories
            [$stateName, $translations] = match ($category) {
                12 => ['safHpiRedundancy', [
                    StateTranslation::define('FULLY_REDUNDANT', 1, Severity::Ok),
                    StateTranslation::define('REDUNDANCY_LOST', 2, Severity::Error),
                    StateTranslation::define('REDUNDANCY_DEGRADED', 3, Severity::Warning),
                    StateTranslation::define('REDUNDANCY_LOST_SUFFICIENT_RESOURCES', 4, Severity::Warning),
                    StateTranslation::define('NON_REDUNDANT_SUFFICIENT_RESOURCES', 5, Severity::Warning),
                    StateTranslation::define('NON_REDUNDANT_INSUFFICIENT_RESOURCES', 6, Severity::Error),
                    StateTranslation::define('REDUNDANCY_DEGRADED_FROM_FULL', 7, Severity::Warning),
                    StateTranslation::define('REDUNDANCY_DEGRADED_FROM_NON', 8, Severity::Warning),
                ]],
                5 => ['safHpiPredFail', [
                    StateTranslation::define('PRED_FAILURE_DEASSERT', 1, Severity::Ok),
                    StateTranslation::define('PRED_FAILURE_ASSERT', 2, Severity::Error),
                ]],
                // such as overcurrent
                6 => ['safHpiLimit', [
                    StateTranslation::define('LIMIT_NOT_EXCEEDED', 1, Severity::Ok),
                    StateTranslation::define('LIMIT_EXCEEDED', 2, Severity::Error),
                ]],
                // such as the IPMC power on self test
                7 => ['safHpiPerformance', [
                    StateTranslation::define('PERFORMANCE_MET', 1, Severity::Ok),
                    StateTranslation::define('PERFORMANCE_LAGS', 2, Severity::Error),
                ]],
                default => [null, []],
            };

            $current = collect($translations)->first(fn (StateTranslation $translation): bool => $translation->state_descr === ($state['event'] ?? null));
            if ($stateName === null || $current === null) {
                continue;
            }

            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => "$base.4.9.3.1.4.$stateIndex",
                'sensor_index' => $stateIndex,
                'sensor_type' => $stateName,
                'sensor_descr' => $descr,
                'sensor_current' => $current->state_value,
                'group' => $location ?: 'Shelf',
            ])->withStates($translations));
        }

        return $sensors;
    }

    /**
     * Walk columns of an HPI table, keyed by index then column name, text values decoded.
     *
     * @param  array<int|string, string>  $columns  column oid below the entry => name
     * @return array<string, array<string, string>>
     */
    private function walkSafHpiColumns(string $entry, array $columns, bool $required = true): array
    {
        $response = SnmpQuery::allowUnordered()->numeric()->walk(array_map(fn (int|string $column): string => "$entry.$column", array_keys($columns)));
        if ($required) {
            $response->throwIfConnectionError();
        }

        $entry = ltrim($entry, '.');
        $rows = [];
        foreach ($response->values() as $oid => $value) {
            $oid = ltrim((string) $oid, '.');
            foreach ($columns as $column => $name) {
                $prefix = "$entry.$column.";
                if (str_starts_with($oid, $prefix)) {
                    $value = trim((string) $value, '" ');
                    // readings and thresholds are text padded with null bytes, so net-snmp prints them as hex
                    // only decode hex bytes, integers such as 12 must stay as they are
                    if (preg_match('/^[0-9a-f]{2}( [0-9a-f]{2})+$/i', $value)) {
                        $value = StringHelpers::decodeSnmpHexText($value);
                    }
                    $rows[substr($oid, strlen($prefix))][$name] = trim($value, "\0 \"");
                    break;
                }
            }
        }

        return $rows;
    }

    /**
     * Short location from an HPI entity path, such as {ADVANCEDTCA_CHASSIS,0}{PHYSICAL_SLOT,1}{PICMG_FRONT_BLADE,1}
     */
    private function safHpiLocation(string $entityPath): string
    {
        $labels = [
            'SHELF_MANAGER_SLOT' => 'ShM',
            'PHYSICAL_SLOT' => 'Slot',
            'FAN_TRAY_SLOT' => 'Fan Tray',
            'POWER_ENTRY_MODULE_SLOT' => 'PEM',
            'RTM_SLOT' => 'RTM',
        ];

        preg_match_all('/\{(\w+),(\d+)\}/', $entityPath, $matches, PREG_SET_ORDER);
        $parts = [];
        foreach ($matches as [, $type, $number]) {
            if (isset($labels[$type])) {
                $parts[] = $type === 'RTM_SLOT' ? 'RTM' : "$labels[$type] $number";
            }
        }

        return implode(' ', $parts);
    }

    /**
     * The first readable threshold of the given names, IsReadable true(1).
     *
     * @param  array<string, string>  $limits
     */
    private function safHpiLimit(array $limits, string ...$names): ?float
    {
        foreach ($names as $name) {
            if (($limits[$name . 'Readable'] ?? null) === '1' && isset($limits[$name]) && is_numeric($limits[$name])) {
                return (float) $limits[$name];
            }
        }

        return null;
    }
}
