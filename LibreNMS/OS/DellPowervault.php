<?php

declare(strict_types=1);

/**
 * DellPowervault.php
 *
 * Dell PowerVault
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
use App\Models\StateTranslation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class DellPowervault extends OS
{
    /**
     * All sensors are messages of one column, like "CPU Temperature-Ctlr A: 59 C 138.20F".
     * Messages without a readable value are kept as sensors, so they do not lose their history.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('sensor-messages', SensorType::Charge, SensorType::Current, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverMessageSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::numericIndex()->walk('FCMGMT-MIB::connUnitSensorMessage')->throwIfConnectionError()->pluck('FCMGMT-MIB::connUnitSensorMessage') as $index => $message) {
            foreach ([
                'Charge' => SensorType::Charge,
                'Current' => SensorType::Current,
                'Status' => SensorType::State,
                'Temp' => SensorType::Temperature,
                'Voltage' => SensorType::Voltage,
            ] as $keyword => $type) {
                if (! str_contains($message, $keyword)) {
                    continue;
                }

                $sensor = new Sensor([
                    'sensor_class' => $type->value,
                    'sensor_oid' => ".1.3.6.1.3.94.1.8.1.6.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'dellme',
                    'sensor_descr' => Str::beforeLast($message, ':'),
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => null,
                    'sensor_limit' => null,
                    'sensor_current' => $this->messageValue($type->value, $message),
                ]);

                if ($type === SensorType::State) {
                    $sensor->withStates([
                        StateTranslation::define('OK', 1, Severity::Ok),
                        StateTranslation::define('Not OK', 2, Severity::Error),
                    ]);
                }

                $sensors->push($sensor);
            }
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_type', 'dellme') as $sensor) {
            if (isset($values[$sensor->sensor_id])) {
                $values[$sensor->sensor_id] = $this->messageValue($sensor->sensor_class, $values[$sensor->sensor_id]);
            }
        }

        return array_filter($values, fn ($value): bool => $value !== null);
    }

    /**
     * The value after the last colon, null when it is not in the format of the sensor class
     */
    private function messageValue(string $class, string $message): int|float|null
    {
        $value = Str::afterLast($message, ':');

        if ($class === 'state') {
            return $value === ' OK' ? 1 : 2;
        }

        $patterns = [
            'charge' => '/^ ([0-9]+)%$/',
            'current' => '/^ ([0-9]+\.[0-9]+)A$/',
            'temperature' => '/^ ([0-9]+) C [0-9]+\.[0-9]+F$/',
            'voltage' => '/^ ([0-9]+\.[0-9]+)V$/',
        ];

        return isset($patterns[$class]) && preg_match($patterns[$class], $value, $matches) ? Number::cast($matches[1]) : null;
    }
}
