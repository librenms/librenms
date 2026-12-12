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
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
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
        $sensors = new Collection;

        if (! LibrenmsConfig::getOsSetting($this->getName(), 'sensors.sources.lm-sensors', false)) {
            return $sensors;
        }

        $data = SnmpQuery::hideMib()->walk('LM-SENSORS-MIB::lmSensors')->throwIfConnectionError()->table(1);

        foreach ([
            ['lmTempSensors', SensorType::Temperature, '.1.3.6.1.4.1.2021.13.16.2.1.3', 1000],
            ['lmFanSensors', SensorType::Fanspeed, '.1.3.6.1.4.1.2021.13.16.3.1.3', 1],
            ['lmVoltSensors', SensorType::Voltage, '.1.3.6.1.4.1.2021.13.16.4.1.3', 1000],
        ] as [$table, $type, $oid, $divisor]) {
            foreach ($data as $row) {
                $index = $row[$table . 'Index'] ?? null;
                if ($index === null || empty($row[$table . 'Device'])) {
                    continue;
                }

                $sensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => $type->value,
                    'sensor_oid' => "$oid.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'lmsensors',
                    'sensor_descr' => $row[$table . 'Device'],
                    'sensor_divisor' => $divisor,
                    'sensor_multiplier' => 1,
                    'sensor_current' => (int) ($row[$table . 'Value'] ?? 0) / $divisor,
                    'group' => 'lmsensors',
                    'rrd_type' => 'GAUGE',
                ]));
            }
        }

        return $sensors;
    }
}
