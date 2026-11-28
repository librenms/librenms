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
use LibreNMS\Util\Number;
use SnmpQuery;

class Avtech extends OS
{
    /** an oid under the products subtree, the first group is the product number */
    private const string PRODUCT_OID = '/^\.?1\.3\.6\.1\.4\.1\.20916\.1\.(\d+)(\.|$)/';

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

    /** @var list<string> RoomAlert MAX channel group labels that do not name the sensor */
    private const array MAX_GENERIC_GROUP_LABELS = ['Temperature & Humidity', 'Wireless', 'Temperature', 'Humidity'];

    /** the product number, 0 when the device has none, null when it did not answer, false until it is looked up */
    private int|false|null $product = false;

    /**
     * The yaml has the sensors of every model, only walk those of the product of the device.
     *
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     * @return array<string, array<int|string, mixed>>
     */
    protected function walkSensorYaml(array $yaml): array
    {
        foreach ($yaml as $class => $section) {
            $yaml[$class]['data'] = array_values(array_filter(
                $section['data'] ?? [],
                fn (array $item) => ! preg_match(self::PRODUCT_OID, $item['num_oid'] ?? '', $matches) || $this->isProduct((int) $matches[1]),
            ));
        }

        return parent::walkSensorYaml($yaml);
    }

    /**
     * The sysObjectID is the product oid, the S models have the bare enterprise oid instead.
     * Their product is that of the first oid of the products subtree.
     * Every product matches when the device does not answer.
     */
    private function isProduct(int $product): bool
    {
        if ($this->product === false) {
            $this->product = null;
            $oid = (string) $this->getDevice()->sysObjectID;

            if (! preg_match(self::PRODUCT_OID, $oid)) {
                $response = SnmpQuery::numeric()->next('.1.3.6.1.4.1.20916.1');
                if ($response->hasConnectionError()) {
                    return true;
                }

                $oid = (string) array_key_first($response->values());
            }

            $this->product = preg_match(self::PRODUCT_OID, $oid, $matches) ? (int) $matches[1] : 0;
        }

        return $this->product === null || $this->product === $product;
    }

    /**
     * The channels of the RoomAlert MAX, their type gives the sensor class.
     * They are named after their sensor and, when it has a label of its own, their channel group.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Charge, SensorType::Count, SensorType::Humidity, SensorType::Signal, SensorType::State, SensorType::Temperature)]
    protected function discoverRoomAlertMaxSensors(): Collection
    {
        $sensors = new Collection;
        if (! $this->isProduct(14)) {
            return $sensors;
        }

        // the numeric channelKey is the index of the sensors
        $channels = SnmpQuery::numericIndex()->walk([
            'ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference',
            'ROOMALERT-MAX-BASE-STATION-MIB::channelType',
            'ROOMALERT-MAX-BASE-STATION-MIB::channelValue',
        ])->throwIfConnectionError()->valuesByIndex();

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

            // the group reference is baseMac_sensorMac_groupType_groupIndex
            $groupReference = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference'] ?? '';
            $sensorName = $sensorNames[explode('_', $groupReference)[1] ?? ''] ?? null;
            $groupLabel = $groupLabels[$groupReference] ?? null;
            $name = $groupLabel && ! in_array($groupLabel, self::MAX_GENERIC_GROUP_LABELS) ? $groupLabel : $channelType;

            if ($sensorName === 'Internal Sensor') {
                $descr = "Internal $channelType";
            } elseif ($sensorName) {
                $descr = "$sensorName $name";
            } else {
                $descr = $name;
            }

            if ($type === SensorType::Count) {
                $descr = trim("$descr $channelType");
            }

            $divisor = $type === SensorType::State ? 1 : 100;
            $sensor = new Sensor([
                'sensor_class' => $type->value,
                'sensor_oid' => ".1.3.6.1.4.1.20916.1.14.3.1.1.4.$index",
                'sensor_index' => 'ramax-' . md5((string) $index),
                'sensor_type' => $type === SensorType::State ? 'avtech-switch' : 'avtech',
                'sensor_descr' => $descr,
                'sensor_divisor' => $divisor,
                'sensor_current' => $value / $divisor,
            ]);

            if ($type === SensorType::State) {
                $sensor->withStates([
                    ['value' => 0, 'generic' => -1, 'descr' => 'Off'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'On'],
                ]);
            }

            $sensors->push($sensor);
        }

        return $sensors;
    }

    /**
     * The numbered sensors of the RoomAlert 32E/W, the MIB gives each one its own scalar.
     * It has no labels, its WiSH sensors are where the other models have their labels.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors(SensorType::Humidity, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverRoomAlert32eSensors(): Collection
    {
        $sensors = new Collection;
        if (! $this->isProduct(8)) {
            return $sensors;
        }

        $base = '.1.3.6.1.4.1.20916.1.8.1';
        $data = SnmpQuery::numeric()->walk($base)->throwIfConnectionError()->values();

        foreach ($data as $oid => $value) {
            if (! is_numeric($value)) {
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
                    'sensor_current' => Number::cast($value),
                    'sensor_limit_low' => 0,
                    'sensor_limit' => 5,
                ]));
            } elseif (preg_match('/^1\.6\.(\d+)\.0$/', $suffix, $matches)) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].0",
                    'sensor_type' => 'relay',
                    'sensor_descr' => "Relay $matches[1]",
                    'sensor_current' => Number::cast($value),
                ])->withStates([
                    ['value' => 0, 'generic' => 0, 'descr' => 'Open'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'Closed'],
                ]));
            } elseif (preg_match('/^2\.(\d+)\.1\.0$/', $suffix, $matches) && $value != 0) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].1.0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => "Sensor $matches[1]",
                    'sensor_divisor' => 100,
                    'sensor_current' => $value / 100,
                ]));
            } elseif (preg_match('/^2\.(\d+)\.3\.0$/', $suffix, $matches) && $value >= 2) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Humidity->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].3.0",
                    'sensor_type' => 'avtech',
                    'sensor_descr' => "Sensor $matches[1]",
                    'sensor_divisor' => 100,
                    'sensor_current' => $value / 100,
                ]));
            } elseif (preg_match('/^3\.(\d+)\.0$/', $suffix, $matches)) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::State->value,
                    'sensor_oid' => $oid,
                    'sensor_index' => "$matches[1].0",
                    'sensor_type' => 'switch',
                    'sensor_descr' => "Switch $matches[1]",
                    'sensor_current' => Number::cast($value),
                ])->withStates([
                    ['value' => 0, 'generic' => -1, 'descr' => 'Off'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'On'],
                ]));
            } elseif (preg_match('/^4\.(\d+)\.4\.1\.2\.0$/', $suffix, $matches) && $value != 0) {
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
     * The RoomAlert MAX sensor names by MAC address as the group reference has it, such as 00:BE:44:EA:3E:CA.
     * The numeric index is the six bytes of the address.
     *
     * @return array<string, string>
     */
    private function roomAlertMaxSensorNames(): array
    {
        $names = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::sensorsName')->throwIfConnectionError()->valuesByIndex();

        foreach ($walked as $macAddress => $row) {
            $mac = array_map(fn (string $byte) => sprintf('%02X', (int) $byte), explode('.', (string) $macAddress));
            $names[implode(':', $mac)] = $row['ROOMALERT-MAX-BASE-STATION-MIB::sensorsName'];
        }

        return $names;
    }

    /**
     * The RoomAlert MAX channel group labels by group reference.
     * The numeric index is the length of the reference followed by its characters.
     *
     * @return array<string, string>
     */
    private function roomAlertMaxGroupLabels(): array
    {
        $labels = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel')->throwIfConnectionError()->valuesByIndex();

        foreach ($walked as $groupKey => $row) {
            $parts = explode('.', (string) $groupKey);
            $length = (int) array_shift($parts);
            $reference = implode('', array_map(fn (string $char) => chr((int) $char), array_slice($parts, 0, $length)));
            $labels[$reference] = $row['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel'];
        }

        return $labels;
    }
}
