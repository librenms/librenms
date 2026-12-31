<?php

/**
 * AdvaFsp150.php
 *
 * Adva FSP150CC metro ethernet devices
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

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class AdvaFsp150 extends OS
{
    /**
     * In PHP because the sensors are named after the interface that the ifIndex of the port refers to.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('port-optics', SensorType::Current, SensorType::Dbm, SensorType::Temperature)]
    protected function discoverPortOpticsSensors(): Collection
    {
        $sensors = new Collection;
        $ifNames = SnmpQuery::walk('IF-MIB::ifName')->pluck();

        if (in_array(SnmpQuery::enumStrings()->get('CM-ENTITY-MIB::neType.1')->throwIfConnectionError()->value(), ['ccxg116pro', 'ccxg116proH', 'ccxg120pro', 'aggregation'], true)) {
            $ports = SnmpQuery::enumStrings()->walk([
                'CM-FACILITY-MIB::cmEthernetTrafficPortIfIndex',
                'CM-FACILITY-MIB::cmEthernetTrafficPortOperationalState',
                'CM-FACILITY-MIB::cmEthernetTrafficPortMediaType',
                'CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsLBC',
                'CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPT',
                'CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPR',
                'CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsTemp',
            ])->throwIfConnectionError()->valuesByIndex();

            foreach ($ports as $index => $port) {
                if (($port['CM-FACILITY-MIB::cmEthernetTrafficPortMediaType'] ?? null) !== 'fiber') {
                    continue;
                }

                $stats = $ports["$index.3"] ?? []; // rollover interval, the current values
                $isUp = ($port['CM-FACILITY-MIB::cmEthernetTrafficPortOperationalState'] ?? null) === 'normal';
                $ifIndex = $port['CM-FACILITY-MIB::cmEthernetTrafficPortIfIndex'] ?? null;
                $ifName = $ifNames[$ifIndex] ?? "ifIndex $ifIndex";

                if (! empty($stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPR']) || ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPT'])) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'dbm',
                        'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.21.1.34.$index.3",
                        'sensor_index' => "cmEthernetTrafficPortStatsOPR.$index",
                        'sensor_type' => 'adva_fsp150',
                        'sensor_descr' => "$ifName Rx Power",
                        // null limits are guessed again when the user resets custom limits
                        'sensor_limit_low' => null,
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => null,
                        'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPR'] ?? 0,
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                    ]));

                    $sensors->push(new Sensor([
                        'sensor_class' => 'dbm',
                        'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.21.1.33.$index.3",
                        'sensor_index' => "cmEthernetTrafficPortStatsOPT.$index",
                        'sensor_type' => 'adva_fsp150',
                        'sensor_descr' => "$ifName Tx Power",
                        'sensor_limit_low' => null,
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => null,
                        'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsOPT'] ?? 0,
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                    ]));
                }

                if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsLBC'])) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'current',
                        'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.21.1.32.$index.3",
                        'sensor_index' => "cmEthernetTrafficPortStatsLBC.$index",
                        'sensor_type' => 'adva_fsp150',
                        'sensor_descr' => "$ifName BIAS",
                        'sensor_divisor' => 1000,
                        'sensor_limit_low' => null,
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => null,
                        'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsLBC'] / 1000,
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                    ]));
                }

                if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsTemp'])) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'temperature',
                        'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.21.1.41.$index.3",
                        'sensor_index' => "cmEthernetTrafficPortStatsTemp.$index",
                        'sensor_type' => 'adva_fsp150',
                        'sensor_descr' => $ifName,
                        'sensor_limit_low' => null,
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => null,
                        'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetTrafficPortStatsTemp'],
                        'entPhysicalIndex' => $ifIndex,
                        'entPhysicalIndex_measured' => 'ports',
                    ]));
                }
            }

            return $sensors;
        }

        $ports = SnmpQuery::enumStrings()->walk([
            'CM-FACILITY-MIB::cmEthernetNetPortIfIndex',
            'CM-FACILITY-MIB::cmEthernetNetPortOperationalState',
            'CM-FACILITY-MIB::cmEthernetNetPortMediaType',
            'CM-PERFORMANCE-MIB::cmEthernetNetPortStatsLBC',
            'CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPT',
            'CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPR',
            'CM-PERFORMANCE-MIB::cmEthernetNetPortStatsTemp',
        ])->throwIfConnectionError()->valuesByIndex();

        foreach ($ports as $index => $port) {
            if (($port['CM-FACILITY-MIB::cmEthernetNetPortMediaType'] ?? null) !== 'fiber') {
                continue;
            }

            $stats = $ports["$index.3"] ?? []; // rollover interval, the current values
            $isUp = ($port['CM-FACILITY-MIB::cmEthernetNetPortOperationalState'] ?? null) === 'normal';
            $ifIndex = $port['CM-FACILITY-MIB::cmEthernetNetPortIfIndex'] ?? null;
            $ifName = $ifNames[$ifIndex] ?? "ifIndex $ifIndex";

            if (! empty($stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPR']) || ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPT'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.5.1.34.$index.3",
                    'sensor_index' => "cmEthernetNetPortStatsOPR.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName Rx Power",
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPR'] ?? 0,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));

                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.5.1.33.$index.3",
                    'sensor_index' => "cmEthernetNetPortStatsOPT.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName Tx Power",
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsOPT'] ?? 0,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }

            if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsLBC'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.5.1.32.$index.3",
                    'sensor_index' => "cmEthernetNetPortStatsLBC.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName BIAS",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsLBC'] / 1000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }

            if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsTemp'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.5.1.40.$index.3",
                    'sensor_index' => "cmEthernetNetPortStatsTemp.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => $ifName,
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetNetPortStatsTemp'],
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }
        }

        $ports = SnmpQuery::enumStrings()->walk([
            'CM-FACILITY-MIB::cmEthernetAccPortIfIndex',
            'CM-FACILITY-MIB::cmEthernetAccPortOperationalState',
            'CM-FACILITY-MIB::cmEthernetAccPortMediaType',
            'CM-PERFORMANCE-MIB::cmEthernetAccPortStatsLBC',
            'CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPT',
            'CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPR',
            'CM-PERFORMANCE-MIB::cmEthernetAccPortStatsTemp',
        ])->throwIfConnectionError()->valuesByIndex();

        foreach ($ports as $index => $port) {
            if (($port['CM-FACILITY-MIB::cmEthernetAccPortMediaType'] ?? null) !== 'fiber') {
                continue;
            }

            $stats = $ports["$index.3"] ?? []; // rollover interval, the current values
            $isUp = ($port['CM-FACILITY-MIB::cmEthernetAccPortOperationalState'] ?? null) === 'normal';
            $ifIndex = $port['CM-FACILITY-MIB::cmEthernetAccPortIfIndex'] ?? null;
            $ifName = $ifNames[$ifIndex] ?? "ifIndex $ifIndex";

            if (! empty($stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPR']) || ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPT'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.1.1.34.$index.3",
                    'sensor_index' => "cmEthernetAccPortStatsOPR.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName Rx Power",
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPR'] ?? 0,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));

                $sensors->push(new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.1.1.33.$index.3",
                    'sensor_index' => "cmEthernetAccPortStatsOPT.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName Tx Power",
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsOPT'] ?? 0,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }

            if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsLBC'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.1.1.32.$index.3",
                    'sensor_index' => "cmEthernetAccPortStatsLBC.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => "$ifName BIAS",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsLBC'] / 1000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }

            if ($isUp && ! empty($stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsTemp'])) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.2544.1.12.5.1.1.1.39.$index.3",
                    'sensor_index' => "cmEthernetAccPortStatsTemp.$index",
                    'sensor_type' => 'adva_fsp150',
                    'sensor_descr' => $ifName,
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $stats['CM-PERFORMANCE-MIB::cmEthernetAccPortStatsTemp'],
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }
        }

        return $sensors;
    }
}
