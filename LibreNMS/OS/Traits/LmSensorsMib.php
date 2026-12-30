<?php

/**
 * LmSensorsMib.php
 *
 * Discover sensors from LM-SENSORS-MIB of the Net-SNMP agent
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

use App\Facades\LibrenmsConfig;
use App\Models\Sensor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\IntegerType;
use LibreNMS\Enum\SensorType;
use LibreNMS\Util\Number;
use SnmpQuery;

trait LmSensorsMib
{
    /**
     * LM-SENSORS-MIB temperature, fan and voltage tables of OS that have the sensors.sources.lm-sensors setting
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('lm-sensors', SensorType::Fanspeed, SensorType::Temperature, SensorType::Voltage)]
    public function discoverLmSensors(): Collection
    {
        if (! LibrenmsConfig::getOsSetting($this->getName(), 'sensors.sources.lm-sensors', false)) {
            return new Collection;
        }

        return SnmpQuery::walk('LM-SENSORS-MIB::lmSensors')
            ->throwIfConnectionError()
            ->mapTable(function (array $row, string $index): array {
                $sensors = [];

                if (isset($row['LM-SENSORS-MIB::lmTempSensorsDevice'], $row['LM-SENSORS-MIB::lmTempSensorsValue'])) {
                    $sensors[] = new Sensor([
                        'poller_type' => 'snmp',
                        'sensor_class' => SensorType::Temperature->value,
                        'sensor_oid' => ".1.3.6.1.4.1.2021.13.16.2.1.3.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'lmsensors',
                        'sensor_descr' => $row['LM-SENSORS-MIB::lmTempSensorsDevice'],
                        'sensor_divisor' => 1000,
                        'sensor_multiplier' => 1,
                        'sensor_current' => self::signedLmSensorsValue($row['LM-SENSORS-MIB::lmTempSensorsValue']) / 1000,
                        'group' => 'lmsensors',
                        'rrd_type' => 'GAUGE',
                    ]);
                }

                if (isset($row['LM-SENSORS-MIB::lmFanSensorsDevice'], $row['LM-SENSORS-MIB::lmFanSensorsValue'])) {
                    $sensors[] = new Sensor([
                        'poller_type' => 'snmp',
                        'sensor_class' => SensorType::Fanspeed->value,
                        'sensor_oid' => ".1.3.6.1.4.1.2021.13.16.3.1.3.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'lmsensors',
                        'sensor_descr' => $row['LM-SENSORS-MIB::lmFanSensorsDevice'],
                        'sensor_divisor' => 1,
                        'sensor_multiplier' => 1,
                        'sensor_current' => $row['LM-SENSORS-MIB::lmFanSensorsValue'],
                        'group' => 'lmsensors',
                        'rrd_type' => 'GAUGE',
                    ]);
                }

                if (isset($row['LM-SENSORS-MIB::lmVoltSensorsDevice'], $row['LM-SENSORS-MIB::lmVoltSensorsValue'])) {
                    $sensors[] = new Sensor([
                        'poller_type' => 'snmp',
                        'sensor_class' => SensorType::Voltage->value,
                        'sensor_oid' => ".1.3.6.1.4.1.2021.13.16.4.1.3.$index",
                        'sensor_index' => $index,
                        'sensor_type' => 'lmsensors',
                        'sensor_descr' => $row['LM-SENSORS-MIB::lmVoltSensorsDevice'],
                        'sensor_divisor' => 1000,
                        'sensor_multiplier' => 1,
                        'sensor_current' => self::signedLmSensorsValue($row['LM-SENSORS-MIB::lmVoltSensorsValue']) / 1000,
                        'group' => 'lmsensors',
                        'rrd_type' => 'GAUGE',
                    ]);
                }

                return $sensors;
            })->collapse();
    }

    /**
     * @param  EloquentCollection<int, Sensor>  $sensors
     * @param  array<int, string>  $values  by sensor_id
     * @return array<int, int|string>
     */
    private function signLmSensorsValues(EloquentCollection $sensors, array $values): array
    {
        foreach ($sensors->where('sensor_type', 'lmsensors')->whereIn('sensor_class', ['temperature', 'voltage']) as $sensor) {
            if (isset($values[$sensor->sensor_id])) {
                $values[$sensor->sensor_id] = self::signedLmSensorsValue($values[$sensor->sensor_id]);
            }
        }

        return $values;
    }

    /**
     * Net-SNMP reports negative temperatures and voltages as Gauge32, they wrap around to large positive values
     */
    private static function signedLmSensorsValue(string $value): int
    {
        return Number::constrainInteger((int) $value, IntegerType::Int32);
    }
}
