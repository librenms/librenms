<?php

/**
 * Liebert.php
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
 * @author     Andrei-Alexandru Bleortu
 */

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class Liebert extends OS
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device);

        if ($this->isCoolingUnit()) {
            $device->type = 'environment';
        }
    }

    /**
     * Cooling units with IS-UNITY firmware 8.x do not have LIEBERT-GP-ENVIRONMENTAL-MIB, their readings are in the flexible table.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('flexible', SensorType::Current, SensorType::Frequency, SensorType::Humidity, SensorType::Percent, SensorType::Power, SensorType::Pressure, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverFlexibleSensors(): Collection
    {
        $sensors = new Collection;

        if (! $this->isCoolingUnit() || $this->hasEnvironmentalMib()) {
            return $sensors;
        }

        // lgpFlexibleEntryUnitsOfMeasureEnum => class and multiplier
        $units = [
            4100 => [SensorType::Voltage, 1],
            4106 => [SensorType::Current, 1],
            4115 => [SensorType::Power, 1000], // kW
            4119 => [SensorType::Frequency, 1],
            4124 => [SensorType::Percent, 1],
            4125 => [SensorType::Temperature, 1],
            4132 => [SensorType::Humidity, 1],
            4141 => [SensorType::Pressure, 100], // bar
        ];

        $rows = SnmpQuery::numericIndex()->walk([
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryIntegerValue',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnsignedIntegerValue',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDecimalPosition',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryAccessibility',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnitsOfMeasureEnum',
        ])->throwIfConnectionError()->valuesByIndex();
        $instances = array_count_values(array_map(fn (string $index): string => Str::beforeLast($index, '.'), array_keys($rows)));

        foreach ($rows as $index => $row) {
            $unit = $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnitsOfMeasureEnum'] ?? 0;
            $readOnly = ($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryAccessibility'] ?? null) == 1;

            if (! isset($units[$unit]) || ! $readOnly) {
                continue; // setpoints are writable
            }

            // a row has either a signed or an unsigned value, the maximum means that the sensor is not present
            if (isset($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryIntegerValue'])) {
                $value = $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryIntegerValue'];
                $column = 10;
                $notPresent = 2147483647;
            } else {
                $value = $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnsignedIntegerValue'] ?? null;
                $column = 20;
                $notPresent = 4294967295;
            }

            if (! is_numeric($value) || $value == $notPresent) {
                continue;
            }

            [$class, $multiplier] = $units[$unit];
            $divisor = 10 ** Number::cast($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDecimalPosition'] ?? 0);
            $descr = $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel'] ?? $index;
            if ($instances[Str::beforeLast($index, '.')] > 1) {
                $descr .= ' ' . Str::afterLast($index, '.');
            }

            $sensors->push(new Sensor([
                'poller_type' => 'snmp',
                'sensor_class' => $class->value,
                'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.9.30.1.$column.$index",
                'sensor_index' => $index,
                'sensor_type' => 'liebert',
                'sensor_descr' => $descr,
                'sensor_divisor' => $divisor,
                'sensor_multiplier' => $multiplier,
                'sensor_current' => $value * $multiplier / $divisor,
            ]));
        }

        return $sensors;
    }

    private function hasEnvironmentalMib(): bool
    {
        return SnmpQuery::walk('LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperature')->throwIfConnectionError()->values() !== [];
    }

    /**
     * The same card is used in UPS, power distribution and cooling units
     */
    private function isCoolingUnit(): bool
    {
        $product = SnmpQuery::cache()->numeric()->get('LIEBERT-GP-AGENT-MIB::lgpAgentDeviceId.1')->throwIfConnectionError()->value();

        return Str::startsWith($product, [
            '.1.3.6.1.4.1.476.1.42.4.3.', // lgpAcProducts
            '.1.3.6.1.4.1.476.1.42.4.12.', // lgpAcPACCProducts
        ]);
    }
}
