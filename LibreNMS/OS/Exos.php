<?php

declare(strict_types=1);

/**
 * Exos.php
 *
 * Extreme EXOS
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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class Exos extends OS
{
    /**
     * In PHP because the values are in messages that can have other numbers, like "Voltage 12V Rail Loc: left-PSU: 12.46V"
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('fcmgmt-messages', SensorType::Current, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverMessageSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::numericIndex()->walk([
            'FCMGMT-MIB::connUnitSensorIndex',
            'FCMGMT-MIB::connUnitSensorName',
            'FCMGMT-MIB::connUnitSensorMessage',
        ])->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            foreach ($this->parseMessage($row['FCMGMT-MIB::connUnitSensorMessage'] ?? '') as $class => $value) {
                $sensors->push(new Sensor([
                    'sensor_class' => $class,
                    'sensor_oid' => ".1.3.6.1.3.94.1.8.1.6.$index",
                    'sensor_index' => $row['FCMGMT-MIB::connUnitSensorIndex'],
                    'sensor_type' => 'exos',
                    'sensor_descr' => $row['FCMGMT-MIB::connUnitSensorName'] ?? '',
                    // null limits are guessed again when the user resets custom limits
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $value,
                ]));
            }
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors as $sensor) {
            if (isset($values[$sensor->sensor_id])) {
                $values[$sensor->sensor_id] = $this->parseMessage((string) $values[$sensor->sensor_id])[$sensor->sensor_class] ?? $values[$sensor->sensor_id];
            }
        }

        return $values;
    }

    /**
     * The values by sensor class in messages like "CPU Temperature-Ctlr B: 67 C 152.60F"
     *
     * @return array{current?: string, temperature?: string, voltage?: string}
     */
    private function parseMessage(string $message): array
    {
        $values = [];

        foreach ([
            'current' => '/Current.* ([: 0-9.]+)A/',
            'temperature' => '/Temp.* ([: 0-9]+) C/',
            'voltage' => '/Voltage.* ([: 0-9.]+)V/',
        ] as $class => $pattern) {
            if (preg_match($pattern, $message, $matches)) {
                $values[$class] = trim($matches[1]);
            }
        }

        return $values;
    }
}
