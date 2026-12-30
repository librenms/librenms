<?php

declare(strict_types=1);

/**
 * OrvaldiUps.php
 *
 * UPS with a Voltronic Power SNMP card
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
 * @copyright  2026 LibreNMS contributors
 * @author     LibreNMS contributors
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;

class OrvaldiUps extends OS
{
    /**
     * APC Easy UPS cards report 65535 estimated minutes remaining when the UPS has no estimate.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ups-mib', SensorType::Charge, SensorType::Count, SensorType::Current, SensorType::Frequency, SensorType::Load, SensorType::Power, SensorType::Runtime, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    public function discoverUpsMibSensors(): Collection
    {
        return parent::discoverUpsMibSensors()->reject(fn (Sensor $sensor): bool => $sensor->sensor_oid === '.1.3.6.1.2.1.33.1.2.3.0' && $sensor->sensor_current == 65535);
    }
}
