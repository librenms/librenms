<?php

/**
 * Ats.php
 *
 * Automatic Transfer Switch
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

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class Ats extends OS
{
    /**
     * The set points are used as critical limits, warn 5 degrees before them
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('system-temperature', SensorType::Temperature)]
    protected function discoverSystemTemperature(): Collection
    {
        $response = SnmpQuery::get([
            'ATS-MIB::atsMiscellaneousGroupAtsSystemTemperture.0',
            'ATS-MIB::emdConfigTempHighSetPoint.0',
            'ATS-MIB::emdConfigTempLowSetPoint.0',
        ])->throwIfConnectionError();

        $temperature = $response->value('ATS-MIB::atsMiscellaneousGroupAtsSystemTemperture.0');
        if (! is_numeric($temperature)) {
            return new Collection;
        }

        $high = $response->value('ATS-MIB::emdConfigTempHighSetPoint.0');
        $low = $response->value('ATS-MIB::emdConfigTempLowSetPoint.0');

        return new Collection([
            new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => '.1.3.6.1.4.1.37662.1.2.2.1.1.5.1.0',
                'sensor_index' => 'atsMiscellaneousGroupAtsSystemTemperture',
                'sensor_type' => 'ats',
                'sensor_descr' => 'System',
                'sensor_current' => $temperature,
                'sensor_limit_low' => is_numeric($low) ? $low : null,
                'sensor_limit_low_warn' => is_numeric($low) ? $low + 5 : null,
                'sensor_limit_warn' => is_numeric($high) ? $high - 5 : null,
                'sensor_limit' => is_numeric($high) ? $high : null,
            ]),
        ]);
    }
}
