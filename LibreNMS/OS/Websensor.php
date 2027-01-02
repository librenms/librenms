<?php

/**
 * Websensor.php
 *
 * Comet System Web Sensor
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
use LibreNMS\Util\StringHelpers;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class Websensor extends OS
{
    /**
     * The channels of P85xx and P86xx models, every channel has its own scalars.
     * Not in YAML because the unit of a channel and the firmware change how its values and limits are read.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('channels', SensorType::Temperature)]
    protected function discoverChannelSensors(): Collection
    {
        $sensors = new Collection;
        $values = SnmpQuery::numeric()->walk('.1.3.6.1.4.1.22626.1.5.2')->throwIfConnectionError()->values();

        foreach (range(1, 5) as $channel) { // 6 to 10 are binary inputs
            $temperature = $values[".1.3.6.1.4.1.22626.1.5.2.$channel.3.0"] ?? null;
            if (! is_numeric($temperature) || $temperature == 9999) { // 9999 is not measured
                continue;
            }

            // firmware 4.5.1 has no unit and its limits are not in tenths
            $unit = $values[".1.3.6.1.4.1.22626.1.5.2.$channel.9.0"] ?? null;
            $limitDivisor = $unit === null ? 1 : 10;
            $low = $values[".1.3.6.1.4.1.22626.1.5.2.$channel.6.0"] ?? null;
            $high = $values[".1.3.6.1.4.1.22626.1.5.2.$channel.5.0"] ?? null;

            $sensor = new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => ".1.3.6.1.4.1.22626.1.5.2.$channel.3.0",
                'sensor_index' => $channel,
                'sensor_type' => 'cometsystem-p85xx',
                'sensor_descr' => trim(StringHelpers::decodeSnmpHexText($values[".1.3.6.1.4.1.22626.1.5.2.$channel.1.0"] ?? ''), ' "'),
                'sensor_divisor' => 10,
                'sensor_current' => $temperature / 10,
                'sensor_limit_low' => is_numeric($low) ? $low / $limitDivisor : null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => is_numeric($high) ? $high / $limitDivisor : null,
                'user_func' => null, // clears it when the unit is changed back to Celsius
            ]);

            // the unit has a degree sign that snmp may return as hex
            if (str_contains(StringHelpers::decodeSnmpHexText($unit ?? ''), 'F')) {
                $sensor->user_func = 'fahrenheit_to_celsius';
                foreach (['sensor_current', 'sensor_limit_low', 'sensor_limit'] as $field) {
                    if ($sensor->$field !== null) {
                        $sensor->$field = UserFuncHelper::apply('fahrenheit_to_celsius', $sensor->$field);
                    }
                }
            }

            $sensors->push($sensor);
        }

        return $sensors;
    }
}
