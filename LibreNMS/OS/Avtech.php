<?php

/**
 * Avtech.php
 *
 * AVTECH Room Alert and TemPageR environment monitors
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

class Avtech extends OS
{
    /** @var list<string> group labels that do not name the sensor */
    private const array GENERIC_GROUP_LABELS = ['Temperature & Humidity', 'Wireless', 'Temperature', 'Humidity'];

    /** @var array<string, SensorType> RoomAlert MAX channel types */
    private const array MAX_CHANNEL_TYPES = [
        'Temperature' => SensorType::Temperature,
        'Humidity' => SensorType::Humidity,
        'Battery Strength' => SensorType::Charge,
        'Signal Strength' => SensorType::Signal,
        'PM2.5' => SensorType::Count,
        'PM10' => SensorType::Count,
        'Switch' => SensorType::State,
    ];

    /**
     * The numbered sensors of the RoomAlert 32E/W and 32S, the MIBs give each one its own scalar.
     * The 32S names them in the labels subtree, the 32E/W has its WiSH sensors there instead.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Humidity, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverRoomAlert32Sensors(): Collection
    {
        return $this->discoverRoomAlert32('8', false)
            ->merge($this->discoverRoomAlert32('11', true));
    }

    /**
     * The channels of the RoomAlert MAX, their type gives the sensor class.
     * They are named after their sensor and, when it is not a generic one, their channel group.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Charge, SensorType::Count, SensorType::Humidity, SensorType::Signal, SensorType::State, SensorType::Temperature)]
    protected function discoverRoomAlertMaxSensors(): Collection
    {
        $sensors = new Collection;
        // the numeric channelKey is kept, the sensors are indexed by it
        $channels = SnmpQuery::numericIndex()->walk([
            'ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference',
            'ROOMALERT-MAX-BASE-STATION-MIB::channelType',
            'ROOMALERT-MAX-BASE-STATION-MIB::channelValue',
        ])->valuesByIndex();

        if (empty($channels)) {
            return $sensors;
        }

        $sensorNames = $this->roomAlertMaxSensorNames();
        $groupLabels = $this->roomAlertMaxGroupLabels();

        foreach ($channels as $index => $channel) {
            $channelType = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelType'] ?? '';
            $type = self::MAX_CHANNEL_TYPES[$channelType] ?? null;
            $value = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelValue'] ?? null;
            if ($type === null || ! is_numeric($value)) {
                continue;
            }

            // channelGroupReference is the channelGroupKey: baseMac_sensorMac_groupType_groupIndex
            $groupReference = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference'] ?? '';
            $sensorName = $sensorNames[explode('_', $groupReference)[1] ?? ''] ?? null;
            $groupLabel = $groupLabels[$groupReference] ?? null;
            $namedGroup = $groupLabel && ! in_array($groupLabel, self::GENERIC_GROUP_LABELS);

            $descr = match (true) {
                $sensorName === 'Internal Sensor' => "Internal $channelType",
                (bool) $sensorName => $sensorName . ' ' . ($namedGroup ? $groupLabel : $channelType),
                $namedGroup => $groupLabel,
                default => $channelType,
            };

            if ($type === SensorType::Count) {
                $descr = trim("$descr $channelType");
            }

            $oid = ".1.3.6.1.4.1.20916.1.14.3.1.1.4.$index";
            $sensorIndex = 'ramax-' . md5((string) $index);

            if ($type === SensorType::State) {
                $sensors->push(new Sensor([
                    'sensor_class' => $type->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => $sensorIndex,
                    'sensor_type' => 'avtech-switch',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 1,
                    'sensor_current' => $value / 1,
                ])->withStates([
                    ['value' => 0, 'generic' => -1, 'descr' => 'Off'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'On'],
                ]));
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => $type->value,
                'sensor_oid' => $oid,
                'sensor_index' => $sensorIndex,
                'sensor_type' => 'avtech',
                'sensor_descr' => $descr,
                'sensor_divisor' => 100,
                'sensor_current' => $value / 100,
            ]));
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    private function discoverRoomAlert32(string $product, bool $hasLabels): Collection
    {
        $sensors = new Collection;
        $base = ".1.3.6.1.4.1.20916.1.$product.1";
        $data = SnmpQuery::numeric()->walk($base)->values();

        $label = (fn (int $group, string $id, string $default): string => $hasLabels ? (trim((string) ($data["$base.4.$group.$id.0"] ?? '')) ?: $default) : $default);

        foreach ($data as $oid => $value) {
            if (! is_numeric($value) || ! str_starts_with($oid, "$base.")) {
                continue;
            }

            $suffix = substr($oid, strlen($base) + 1);

            if (preg_match('/^1\.5\.(\d+)\.0$/', $suffix, $matches)) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Voltage->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => "Analog $matches[1]",
                    'sensor_divisor' => 1,
                    'sensor_current' => $value / 1,
                ])->fill([
                    'sensor_limit_low' => 0,
                    'sensor_limit' => 5,
                ]));
            } elseif (preg_match('/^1\.6\.(\d+)\.0$/', $suffix, $matches)) {
                $descr = $label(5, $matches[1], "Relay $matches[1]");
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].0",
                    'sensor_type' => 'relay',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 1,
                    'sensor_current' => $value / 1,
                ])->withStates([
                    ['value' => 0, 'generic' => 0, 'descr' => 'Open'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'Closed'],
                ]));
            } elseif (preg_match('/^2\.(\d+)\.1\.0$/', $suffix, $matches) && $value != 0) {
                $descr = $label(2, $matches[1], "Sensor $matches[1]");
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].1.0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 100,
                    'sensor_current' => $value / 100,
                ]));
            } elseif (preg_match('/^2\.(\d+)\.3\.0$/', $suffix, $matches) && $value >= 2) {
                $descr = $label(2, $matches[1], "Sensor $matches[1]");
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Humidity->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].3.0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 100,
                    'sensor_current' => $value / 100,
                ]));
            } elseif (preg_match('/^3\.(\d+)\.0$/', $suffix, $matches)) {
                $descr = $label(3, $matches[1], "Switch $matches[1]");
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].0",
                    'sensor_type' => 'switch',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 1,
                    'sensor_current' => $value / 1,
                ])->withStates([
                    ['value' => 0, 'generic' => -1, 'descr' => 'Off'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'On'],
                ]));
            } elseif (! $hasLabels && preg_match('/^4\.(\d+)\.4\.1\.2\.0$/', $suffix, $matches) && $value != 0) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].4.1.2.0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => "WiSH $matches[1] Internal",
                    'sensor_divisor' => 100,
                    'sensor_current' => $value / 100,
                ]));
            }
        }

        return $sensors;
    }

    /**
     * The sensorsName of the RoomAlert MAX sensors by MAC address in the format of channelGroupKey, such as 00:BE:44:EA:3E:CA.
     * The numeric sensorsMacAddress index is the six bytes of the address.
     *
     * @return array<string, string>
     */
    private function roomAlertMaxSensorNames(): array
    {
        $names = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::sensorsName')->valuesByIndex();

        foreach ($walked as $macAddress => $row) {
            $name = $row['ROOMALERT-MAX-BASE-STATION-MIB::sensorsName'];
            $mac = array_map(fn (string $byte) => sprintf('%02X', (int) $byte), explode('.', (string) $macAddress));
            $names[implode(':', $mac)] = $name;
        }

        return $names;
    }

    /**
     * The channelGroupLabel of the RoomAlert MAX channel groups by channelGroupKey.
     * The numeric channelGroupKey index is the length followed by the characters of the key.
     *
     * @return array<string, string>
     */
    private function roomAlertMaxGroupLabels(): array
    {
        $labels = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel')->valuesByIndex();

        foreach ($walked as $groupKey => $row) {
            $label = $row['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel'];
            $parts = explode('.', (string) $groupKey);
            $length = (int) array_shift($parts);
            $labels[implode('', array_map(fn (string $char) => chr((int) $char), array_slice($parts, 0, $length)))] = $label;
        }

        return $labels;
    }
}
