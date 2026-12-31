<?php

/**
 * Teracom.php
 *
 * Teracom TCW monitoring and control devices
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
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class Teracom extends OS
{
    /**
     * The probes attached to the sensor inputs. In PHP because yaml needs 48 items and walks every
     * column of the models that do not answer.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('probes', SensorType::Temperature, SensorType::Humidity)]
    protected function discoverProbeSensors(): Collection
    {
        $sensors = new Collection;

        foreach ([2 => 'TCW220', 3 => 'TCW241'] as $modelId => $model) {
            // the display hint of the MIB scales the walked values and limits, polling reads the value x1000
            $data = SnmpQuery::walk("TERACOM-$model-MIB::" . strtolower($model))->throwIfConnectionError()->valuesByIndex()[0] ?? [];
            $isFahrenheit = ($data["TERACOM-$model-MIB::temperatureUnit"] ?? null) == 1;
            $number = fn (?string $value): int|float|null => is_numeric($value) ? Number::cast($value) : null;
            $celsius = fn (?string $value): int|float|null => $isFahrenheit && is_numeric($value) ? UserFuncHelper::apply('fahrenheit_to_celsius', Number::cast($value)) : $number($value);

            foreach (range(1, 8) as $input) {
                // the device adds the type of an attached probe to the description
                $descr = $data["TERACOM-$model-MIB::s{$input}description"] ?? '';

                if (Str::contains($descr, [':TST1', ':TSH2']) && isset($data["TERACOM-$model-MIB::s{$input}1Int"])) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'temperature',
                        'sensor_oid' => ".1.3.6.1.4.1.38783.$modelId.3.1.$input.1.0",
                        'sensor_index' => "{$model}s{$input}1Int",
                        'sensor_type' => 'teracom',
                        'sensor_descr' => $descr,
                        'sensor_divisor' => 1000,
                        'sensor_limit_low' => $celsius($data["TERACOM-$model-MIB::s{$input}1MINInt"] ?? null),
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => $celsius($data["TERACOM-$model-MIB::s{$input}1MAXInt"] ?? null),
                        'sensor_current' => $celsius($data["TERACOM-$model-MIB::s{$input}1Int"] ?? null),
                        'user_func' => $isFahrenheit ? 'fahrenheit_to_celsius' : null,
                    ]));
                }

                if (Str::contains($descr, ':TSH2') && isset($data["TERACOM-$model-MIB::s{$input}2Int"])) {
                    $sensors->push(new Sensor([
                        'sensor_class' => 'humidity',
                        'sensor_oid' => ".1.3.6.1.4.1.38783.$modelId.3.1.$input.2.0",
                        'sensor_index' => "{$model}s{$input}2Int",
                        'sensor_type' => 'teracom',
                        'sensor_descr' => $descr,
                        'sensor_divisor' => 1000,
                        'sensor_limit_low' => $number($data["TERACOM-$model-MIB::s{$input}2MINInt"] ?? null),
                        'sensor_limit_low_warn' => null,
                        'sensor_limit_warn' => null,
                        'sensor_limit' => $number($data["TERACOM-$model-MIB::s{$input}2MAXInt"] ?? null),
                        'sensor_current' => $number($data["TERACOM-$model-MIB::s{$input}2Int"] ?? null),
                    ]));
                }
            }
        }

        return $sensors;
    }
}
