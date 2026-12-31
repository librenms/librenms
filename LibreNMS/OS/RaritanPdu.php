<?php

/**
 * RaritanPdu.php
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

class RaritanPdu extends OS
{
    /**
     * The sensor has always been indexed by the last inlet pole (such as 1.3), without inlets the index is empty
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('processor-temperature', SensorType::Temperature)]
    protected function discoverProcessorTemperature(): Collection
    {
        $unit = SnmpQuery::get([
            'PDU-MIB::unitCpuTemp.0',
            'PDU-MIB::unitTempLowerCritical.0',
            'PDU-MIB::unitTempLowerWarning.0',
            'PDU-MIB::unitTempUpperWarning.0',
            'PDU-MIB::unitTempUpperCritical.0',
        ])->throwIfConnectionError()->values();

        $temperature = $unit['PDU-MIB::unitCpuTemp.0'] ?? null;
        if (! is_numeric($temperature)) {
            return new Collection;
        }

        $poleCounts = SnmpQuery::walk('PDU-MIB::inletPoleCount')->throwIfConnectionError()->pluck();

        return new Collection([new Sensor([
            'poller_type' => 'snmp',
            'sensor_class' => 'temperature',
            'sensor_oid' => '.1.3.6.1.4.1.13742.4.1.3.1.5.0',
            'sensor_index' => $poleCounts === [] ? '' : array_key_last($poleCounts) . '.' . array_last($poleCounts),
            'sensor_type' => 'raritan',
            'sensor_descr' => 'Processor Temp',
            'sensor_divisor' => 10,
            'sensor_current' => $temperature / 10,
            'sensor_limit_low' => $unit['PDU-MIB::unitTempLowerCritical.0'] ?? null,
            'sensor_limit_low_warn' => $unit['PDU-MIB::unitTempLowerWarning.0'] ?? null,
            'sensor_limit_warn' => $unit['PDU-MIB::unitTempUpperWarning.0'] ?? null,
            'sensor_limit' => $unit['PDU-MIB::unitTempUpperCritical.0'] ?? null,
        ])]);
    }
}
