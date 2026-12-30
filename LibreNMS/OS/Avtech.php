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
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class Avtech extends OS
{
    private const string PRODUCT_OID = '/^\.?1\.3\.6\.1\.4\.1\.20916\.1\.(\d+)(\.|$)/';

    /**
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     */
    protected function walkSensorYaml(array $yaml): YamlSnmpData
    {
        // only load the mibs of the device's product
        $mibs = [];
        foreach ($yaml as $section) {
            foreach ($section['data'] ?? [] as $item) {
                if (preg_match(self::PRODUCT_OID, (string) ($item['num_oid'] ?? $item['value'] ?? ''), $matches) && $this->isProduct((int) $matches[1])) {
                    $oid = (string) ($item['oid'] ?? $item['value'] ?? '');
                    if (str_contains($oid, '::')) {
                        $mibs[] = explode('::', $oid)[0];
                    }
                }
            }
        }

        if ($mibs === []) {
            return new YamlSnmpData;
        }

        // some agents (RoomAlert 32S) return nothing when a walk starts at a scalar, so walk all products at once
        $rows = SnmpQuery::cache()
            ->options(new SnmpQueryOptions(
                mibs: array_values(array_unique($mibs)),
                numericIndexes: true,
                numericEnums: true,
                numericTimeticks: true,
                printUnits: false,
                applyDisplayHints: false,
                stringFormat: SnmpStringOutput::Ascii,
                quickPrint: SnmpQuickPrint::Equals,
                allowUnderscores: true,
            ))
            ->walk('.1.3.6.1.4.1.20916.1')
            ->throwIfConnectionError()
            ->valuesByIndex();

        $data = new YamlSnmpData;
        foreach ($rows as $index => $row) {
            foreach ($row as $oid => $value) {
                $data->addTableRow($oid, $index, [$oid => $value]);
                $data->setScalar("$oid.$index", (string) $value);
            }
        }

        return $data;
    }

    private function isProduct(int $product): bool
    {
        $oid = (string) $this->getDevice()->sysObjectID;

        // the S models have the bare enterprise oid
        if (! preg_match(self::PRODUCT_OID, $oid)) {
            $response = SnmpQuery::cache()->numeric()->next('.1.3.6.1.4.1.20916.1');
            if ($response->hasConnectionError()) {
                return true;
            }

            $oid = (string) array_key_first($response->values());
        }

        return preg_match(self::PRODUCT_OID, $oid, $matches) && (int) $matches[1] === $product;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('roomalert-max', SensorType::Charge, SensorType::Count, SensorType::Humidity, SensorType::Signal, SensorType::State, SensorType::Temperature)]
    protected function discoverRoomAlertMaxSensors(): Collection
    {
        $sensors = new Collection;
        if (! $this->isProduct(14)) {
            return $sensors;
        }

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
            $type = match ($channelType) {
                'Temperature' => SensorType::Temperature,
                'Humidity' => SensorType::Humidity,
                'Battery Strength' => SensorType::Charge,
                'Signal Strength' => SensorType::Signal,
                'PM2.5', 'PM10' => SensorType::Count,
                'Switch' => SensorType::State,
                default => null,
            };
            $value = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelValue'] ?? null;
            if ($type === null || ! is_numeric($value)) {
                continue;
            }

            // baseMac_sensorMac_groupType_groupIndex
            $groupReference = $channel['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference'] ?? '';
            $sensorName = $sensorNames[explode('_', $groupReference)[1] ?? ''] ?? null;
            $groupLabel = $groupLabels[$groupReference] ?? null;
            // generic group labels do not name the sensor
            $isGenericLabel = in_array($groupLabel, ['Temperature & Humidity', 'Wireless', 'Temperature', 'Humidity']);
            $name = $groupLabel && ! $isGenericLabel ? $groupLabel : $channelType;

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
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('roomalert-32e', SensorType::Humidity, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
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
     * @return array<string, string> by MAC address, such as 00:BE:44:EA:3E:CA
     */
    private function roomAlertMaxSensorNames(): array
    {
        $names = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::sensorsName')->valuesByIndex();

        foreach ($walked as $macAddress => $row) {
            $mac = array_map(fn (string $byte): string => sprintf('%02X', (int) $byte), explode('.', (string) $macAddress));
            $names[implode(':', $mac)] = $row['ROOMALERT-MAX-BASE-STATION-MIB::sensorsName'];
        }

        return $names;
    }

    /**
     * @return array<string, string> by group reference
     */
    private function roomAlertMaxGroupLabels(): array
    {
        $labels = [];
        $walked = SnmpQuery::numericIndex()->walk('ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel')->valuesByIndex();

        foreach ($walked as $groupKey => $row) {
            $parts = explode('.', (string) $groupKey);
            $length = (int) array_shift($parts);
            $reference = implode('', array_map(fn (string $char): string => chr((int) $char), array_slice($parts, 0, $length)));
            $labels[$reference] = $row['ROOMALERT-MAX-BASE-STATION-MIB::channelGroupLabel'];
        }

        return $labels;
    }
}
