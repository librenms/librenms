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

use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\DeviceTypeDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Liebert extends OS implements DeviceTypeDiscovery
{
    public function discoverDeviceType(): ?string
    {
        try {
            return $this->isCoolingUnit() ? 'environment' : null;
        } catch (SnmpConnectionException) {
            return $this->getDeviceArray()['type'] ?? null; // unknown: keep the type it has
        }
    }

    /**
     * IS-UNITY cards on firmware 8.x serve no LIEBERT-GP-ENVIRONMENTAL-MIB, everything they measure is in the
     * flexible table. On UPS and power distribution cards it repeats UPS-MIB and LIEBERT-GP-POWER-MIB.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('flexible', SensorType::Current, SensorType::Frequency, SensorType::Humidity, SensorType::Percent, SensorType::Power, SensorType::Pressure, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverFlexibleSensors(): Collection
    {
        $sensors = new Collection;

        if (! $this->isCoolingUnit()) {
            return $sensors;
        }

        // class and multiplier by lgpFlexibleEntryUnitsOfMeasureEnum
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
        $environmentalClasses = $this->environmentalClasses();

        $rows = SnmpQuery::numericIndex()->walk([
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleExtendedTable',
            'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel',
        ])->throwIfConnectionError()->valuesByIndex();
        $instances = array_count_values(array_map(fn (string $index): string => Str::beforeLast($index, '.'), array_keys($rows)));

        foreach ($rows as $index => $row) {
            [$class, $multiplier] = $units[$row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnitsOfMeasureEnum'] ?? 0] ?? [null, 1];
            $readOnly = ($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryAccessibility'] ?? null) == 1; // the others are setpoints

            if ($class === null || ! $readOnly || in_array($class, $environmentalClasses, true)) {
                continue;
            }

            // a row has a signed or an unsigned value, the maximum is a sensor that is not present
            if (is_numeric($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryIntegerValue'] ?? null)) {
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

            $descr = $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel'] ?? $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataDescription'] ?? $index;
            if ($instances[Str::beforeLast($index, '.')] > 1) {
                $descr .= ' ' . Str::afterLast($index, '.');
            }
            $divisor = 10 ** (int) ($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDecimalPosition'] ?? 0);

            $sensors->push(new Sensor([
                'sensor_class' => $class->value,
                'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.9.30.1.$column.$index",
                'sensor_index' => $index,
                'sensor_type' => 'liebert',
                'sensor_descr' => $descr,
                'sensor_divisor' => $divisor,
                'sensor_multiplier' => $multiplier,
                'sensor_current' => $value / $divisor * $multiplier,
            ]));
        }

        return $sensors;
    }

    /**
     * The sensor classes the card has readings for in LIEBERT-GP-ENVIRONMENTAL-MIB, the flexible table repeats them.
     *
     * @return list<SensorType>
     */
    private function environmentalClasses(): array
    {
        $readings = SnmpQuery::walk([
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementTenthsDegC',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementDegC',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirTemperature',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvSupplyAirTemperature',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRelTenths',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRel',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirHumidity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvSupplyAirHumidity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateCoolingCapacity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFanCapacity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFreeCoolingCapacity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateDehumidifyingCapacity',
            'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateHumidifyingCapacity',
        ])->throwIfConnectionError()->values();

        $classes = [];
        foreach (array_keys(array_filter($readings, is_numeric(...))) as $oid) {
            if (str_contains($oid, 'Capacity')) {
                $classes[] = SensorType::Percent;
            } elseif (str_contains($oid, 'Humidity')) {
                $classes[] = SensorType::Humidity;
            } else {
                $classes[] = SensorType::Temperature;
            }
        }

        return $classes;
    }

    /**
     * The same card serves UPS, power distribution and cooling units, lgpAgentDeviceId is the product it manages.
     *
     * @throws SnmpConnectionException when the device did not answer, it may still be a cooling unit
     */
    private function isCoolingUnit(): bool
    {
        return Str::startsWith(
            SnmpQuery::cache()->numeric()->get('LIEBERT-GP-AGENT-MIB::lgpAgentDeviceId.1')->throwIfConnectionError()->value(),
            [
                '.1.3.6.1.4.1.476.1.42.4.3.', // lgpAcProducts
                '.1.3.6.1.4.1.476.1.42.4.12.', // lgpAcPACCProducts
            ],
        );
    }
}
