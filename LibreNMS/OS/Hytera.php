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
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Enum\SnmpStringOutput;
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
        $temperatureOid = '.1.3.6.1.4.1.40297.1.2.1.2.2.0';
        $voltageOid = '.1.3.6.1.4.1.40297.1.2.1.2.1.0';
        $values = SnmpQuery::options($this->hexOutput())->walk([
            'HYTERA-REPEATER-MIB::rptPaTemprature',
            'HYTERA-REPEATER-MIB::rptVoltage',
        ])->throwIfConnectionError()->values();

        if (isset($values[$temperatureOid])) {
            $sensors->push(new Sensor([
                'sensor_class' => 'temperature',
                'sensor_oid' => $temperatureOid,
                'sensor_index' => '0',
                'sensor_type' => 'hytera',
                'sensor_descr' => 'PA Temperature 0',
                'sensor_current' => self::hexToFloat($values[$temperatureOid], 2),
                'sensor_limit_low' => 0,
                'sensor_limit_low_warn' => 0,
                'sensor_limit_warn' => 70,
                'sensor_limit' => 75,
            ]));
        }

        if (isset($values[$voltageOid])) {
            $voltage = self::hexToFloat($values[$voltageOid], 2);

            // models that do not measure the voltage return -1
            if ($voltage !== '-1.00') {
                $sensors->push(new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => $voltageOid,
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
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        [$floatSensors, $otherSensors] = $sensors->partition('sensor_type', 'hytera');
        $values = parent::pollSensors($otherSensors);

        if ($floatSensors->isNotEmpty()) {
            $data = SnmpQuery::options($this->hexOutput())->get($floatSensors->pluck('sensor_oid')->all())->throwIfConnectionError()->values();

            foreach ($floatSensors as $sensor) {
                $value = self::hexToFloat($data[$sensor->sensor_oid] ?? '', 2);
                if ($value !== null) {
                    $values[$sensor->sensor_id] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * Convert a little-endian IEEE-754 float, sent as 4 hex bytes, to a number with the given decimals.
     */
    public static function hexToFloat(string $hex, int $decimals): ?string
    {
        $hex = str_replace([' ', '"'], '', $hex);
        if (strlen($hex) !== 8 || ! ctype_xdigit($hex)) {
            return null;
        }

        return number_format(unpack('g', (string) hex2bin($hex))[1], $decimals, '.', '');
    }

    /**
     * Without the hex output, floats whose bytes are all printable are returned as text.
     */
    private function hexOutput(): SnmpQueryOptions
    {
        return new SnmpQueryOptions(
            oidFormat: SnmpOidOutput::Numeric,
            stringFormat: SnmpStringOutput::Hex,
            quickPrint: SnmpQuickPrint::Equals,
        );
    }
}
