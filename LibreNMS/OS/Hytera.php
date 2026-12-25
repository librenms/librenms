<?php

/**
 * Hytera.php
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

class Hytera extends OS
{
    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('hytera', SensorType::Temperature, SensorType::Voltage)]
    protected function discoverRepeaterSensors(): Collection
    {
        $sensors = new Collection;
        $values = SnmpQuery::walk([
            'HYTERA-REPEATER-MIB::rptPaTemprature',
            'HYTERA-REPEATER-MIB::rptVoltage',
        ])->throwIfConnectionError()->values();

        $temperature = self::hexToFloat((string) ($values['HYTERA-REPEATER-MIB::rptPaTemprature.0'] ?? ''), 2);
        if ($temperature !== null) {
            $sensors->push(new Sensor([
                'sensor_class' => 'temperature',
                'sensor_oid' => '.1.3.6.1.4.1.40297.1.2.1.2.2.0',
                'sensor_index' => '0',
                'sensor_type' => 'hytera',
                'sensor_descr' => 'PA Temperature 0',
                'sensor_current' => $temperature,
                'sensor_limit_low' => 0,
                'sensor_limit_low_warn' => 0,
                'sensor_limit_warn' => 70,
                'sensor_limit' => 75,
            ]));
        }

        // models that do not measure the voltage return -1
        $voltage = self::hexToFloat((string) ($values['HYTERA-REPEATER-MIB::rptVoltage.0'] ?? ''), 2);
        if ($voltage !== null && $voltage != -1) {
            $sensors->push(new Sensor([
                'sensor_class' => 'voltage',
                'sensor_oid' => '.1.3.6.1.4.1.40297.1.2.1.2.1.0',
                'sensor_index' => '0',
                'sensor_type' => 'hytera',
                'sensor_descr' => 'Voltage 0',
                'sensor_current' => $voltage,
                'sensor_limit_low' => 11,
                'sensor_limit_low_warn' => 11.5,
                'sensor_limit_warn' => 14.5,
                'sensor_limit' => 15,
            ]));
        }

        return $sensors;
    }

    /**
     * The parent fetches strings as ascii, which replaces the unprintable bytes of the floats with dots.
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        [$floatSensors, $otherSensors] = $sensors->partition('sensor_type', 'hytera');
        $values = parent::pollSensors($otherSensors);

        if ($floatSensors->isNotEmpty()) {
            $data = SnmpQuery::numeric()->get($floatSensors->pluck('sensor_oid')->all())->throwIfConnectionError()->values();

            foreach ($floatSensors as $sensor) {
                $value = self::hexToFloat((string) ($data[$sensor->sensor_oid] ?? ''), 2);
                if ($value !== null) {
                    $values[$sensor->sensor_id] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * Convert a little-endian IEEE-754 float, sent as hex bytes or as 4 raw bytes, to a number with the given decimals.
     * Null when the input is not 4 bytes.
     */
    public static function hexToFloat(string $number, int $decimals): ?string
    {
        // only surrounding quotes, raw bytes can contain a quote
        if (strlen($number) !== 4 && strlen($number) >= 2 && $number[0] == '"' && $number[-1] == '"') {
            $number = substr($number, 1, -1);
        }

        $hex = str_replace(' ', '', $number);
        if (strlen($number) === 4) {
            $bytes = $number;
        } elseif (strlen($hex) === 8 && ctype_xdigit($hex)) {
            $bytes = (string) hex2bin($hex);
        } else {
            return null;
        }

        return number_format(unpack('g', $bytes)[1], $decimals, '.', '');
    }
}
