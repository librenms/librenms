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
     * Cooling units with IS-UNITY firmware 8.x have their readings only in LIEBERT-GP-FLEXIBLE-MIB, not in LIEBERT-GP-ENVIRONMENTAL-MIB.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('liebert-gp-flexible-mib', SensorType::Current, SensorType::Frequency, SensorType::Humidity, SensorType::Percent, SensorType::Power, SensorType::Pressure, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverFlexibleMibSensors(): Collection
    {
        $sensors = new Collection;

        if (! $this->isCoolingUnit()) {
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

        $environmentalClasses = $this->environmentalClasses();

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

            [$class, $multiplier] = $units[$unit];
            if (in_array($class, $environmentalClasses, true)) {
                continue;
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

    /**
     * The classes that have sensors from LIEBERT-GP-ENVIRONMENTAL-MIB, LIEBERT-GP-FLEXIBLE-MIB repeats those readings
     *
     * @return list<SensorType>
     */
    private function environmentalClasses(): array
    {
        $measurements = [
            [SensorType::Temperature, [
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementTenthsDegC',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementDegC',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirTemperature',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvSupplyAirTemperature',
            ]],
            [SensorType::Humidity, [
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRelTenths',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRel',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirHumidity',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvSupplyAirHumidity',
            ]],
            [SensorType::Percent, [
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateCoolingCapacity',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFanCapacity',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFreeCoolingCapacity',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateDehumidifyingCapacity',
                'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateHumidifyingCapacity',
            ]],
        ];

        $classes = [];
        foreach ($measurements as [$class, $oids]) {
            $values = SnmpQuery::walk($oids)->throwIfConnectionError()->values();
            // the maximum means that the capacity is not available
            if (array_filter($values, fn ($value): bool => is_numeric($value) && $value != 4294967295) !== []) {
                $classes[] = $class;
            }
        }

        return $classes;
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

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('environmental-temperature', SensorType::Temperature)]
    protected function discoverEnvironmentalTemperature(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureTableDegC')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            // the description is an OID, like LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirTemperature
            $descr = Str::after($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureDescrDegC'] ?? '', '::');

            if (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementTenthsDegC'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.1.3.3.1.50.$index",
                    'sensor_index' => "lgpEnvTemperatureMeasurementTenthsDegC.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 10,
                    'sensor_limit_low' => isset($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureLowThresholdTenthsDegC']) ? $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureLowThresholdTenthsDegC'] / 10 : null,
                    'sensor_limit' => isset($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureHighThresholdTenthsDegC']) ? $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureHighThresholdTenthsDegC'] / 10 : null,
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementTenthsDegC'] / 10,
                ]));
            } elseif (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementDegC'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.1.3.3.1.3.$index",
                    'sensor_index' => "lgpEnvTemperatureDescrDegC.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => $descr,
                    'sensor_limit_low' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureLowThresholdDegC'] ?? null,
                    'sensor_limit' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureHighThresholdDegC'] ?? null,
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureMeasurementDegC'],
                ]));
            }

            if (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureSetPointDegC'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.1.3.3.1.6.$index",
                    'sensor_index' => "lgpEnvTemperatureSetPointDegC.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => "Setpoint for $descr",
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvTemperatureSetPointDegC'],
                ]));
            }
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('environmental-humidity', SensorType::Humidity)]
    protected function discoverEnvironmentalHumidity(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityTableRel')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            // the description is an OID, like LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvReturnAirHumidity
            $descr = Str::after($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityDescrRel'] ?? '', '::');

            if (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRelTenths'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'humidity',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.2.2.3.1.50.$index",
                    'sensor_index' => "lgpEnvHumidityMeasurementRelTenths.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => $descr,
                    'sensor_divisor' => 10,
                    'sensor_limit_low' => isset($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityLowThresholdRelTenths']) ? $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityLowThresholdRelTenths'] / 10 : null,
                    'sensor_limit' => isset($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityHighThresholdRelTenths']) ? $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityHighThresholdRelTenths'] / 10 : null,
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRelTenths'] / 10,
                ]));
            } elseif (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRel'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'humidity',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.2.2.3.1.3.$index",
                    'sensor_index' => "lgpEnvHumidityMeasurementRel.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => $descr,
                    'sensor_limit_low' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityLowThresholdRel'] ?? null,
                    'sensor_limit' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityHighThresholdRel'] ?? null,
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumidityMeasurementRel'],
                ]));
            }

            if (is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumiditySetPoint'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'humidity',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.2.2.3.1.6.$index",
                    'sensor_index' => "lgpEnvHumiditySetPoint.$index",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => "Setpoint for $descr",
                    'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvHumiditySetPoint'],
                ]));
            }
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('operating-time', SensorType::Count)]
    protected function discoverOperatingTime(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvOperationalTimeTable')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
            if (! is_numeric($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvOperationTimeValue'] ?? null)) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => 'count',
                'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.4.4.32.1.5.$index",
                'sensor_index' => ".1.3.6.1.4.1.476.1.42.3.4.4.32.1.1.$index",
                'sensor_type' => 'liebert',
                // the point is an OID, like LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvFanPoint
                'sensor_descr' => Str::after($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvOperationTimePoint'] ?? '', '::') . ' - ID ' . ($row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvOperationTimeSubID'] ?? ''),
                'sensor_current' => $row['LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvOperationTimeValue'],
                'group' => 'Operating Time',
            ]));
        }

        return $sensors;
    }

    /**
     * Currents of rack PDUs, their thresholds are a percentage of the rated current
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('pdu-current', SensorType::Current)]
    protected function discoverPduCurrents(): Collection
    {
        $sensors = new Collection;
        $powerSources = SnmpQuery::numericIndex()->walk('LIEBERT-GP-PDU-MIB::lgpPduPsTable')->throwIfConnectionError()->valuesByIndex();
        // the rated current is in 0.1 A
        $limit = fn (?string $rated, ?string $percent): ?float => is_numeric($rated) && $rated > 0 && is_numeric($percent) ? $rated * $percent / 1000 : null;

        foreach (SnmpQuery::numericIndex()->walk('LIEBERT-GP-PDU-MIB::lgpPduPsLineTable')->throwIfConnectionError()->valuesByIndex() as $index => $line) {
            // the line index is the index of its power source and the line
            $rated = $powerSources[Str::beforeLast($index, '.')]['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcInputRated'] ?? null;

            if (is_numeric($line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryEcHundredths'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.8.30.40.1.22.$index",
                    'sensor_index' => "{$index}lgpPduPsLineEntryEcHundredths",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => trim('Total Input Line ' . ($line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryId'] ?? '')),
                    'sensor_divisor' => 100,
                    'sensor_limit_low' => $limit($rated, $line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryEcThrshldUndrAlarm'] ?? null),
                    'sensor_limit_warn' => $limit($rated, $line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryEcThrshldOvrWarn'] ?? null),
                    'sensor_limit' => $limit($rated, $line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryEcThrshldOvrAlarm'] ?? null),
                    'sensor_current' => $line['LIEBERT-GP-PDU-MIB::lgpPduPsLineEntryEcHundredths'] / 100,
                ]));
            }
        }

        foreach ($powerSources as $index => $powerSource) {
            $rated = $powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcInputRated'] ?? null;

            if (is_numeric($powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcNeutral'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.8.30.20.1.70.$index",
                    'sensor_index' => "{$index}lgpPduPsEntryEcNeutral",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => trim('Neutral ' . ($powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryId'] ?? '')),
                    'sensor_divisor' => 10,
                    'sensor_limit_warn' => $limit($rated, $powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcNeutralThrshldOvrWarn'] ?? null),
                    'sensor_limit' => $limit($rated, $powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcNeutralThrshldOvrAlarm'] ?? null),
                    'sensor_current' => $powerSource['LIEBERT-GP-PDU-MIB::lgpPduPsEntryEcNeutral'] / 10,
                ]));
            }
        }

        foreach (SnmpQuery::numericIndex()->walk('LIEBERT-GP-PDU-MIB::lgpPduRbTable')->throwIfConnectionError()->valuesByIndex() as $index => $branch) {
            $rated = $branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcRated'] ?? null;

            if (is_numeric($branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcHundredths'] ?? null)) {
                $sensors->push(new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.476.1.42.3.8.40.20.1.130.$index",
                    'sensor_index' => "{$index}lgpPduRbEntryEcHundredths",
                    'sensor_type' => 'liebert',
                    'sensor_descr' => trim('RMS ' . ($branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryUsrLabel'] ?? '')),
                    'group' => 'Line to Neutral',
                    'sensor_divisor' => 100,
                    'sensor_limit_low' => $limit($rated, $branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcThrshldUndrAlm'] ?? null),
                    'sensor_limit_warn' => $limit($rated, $branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcThrshldOvrWarn'] ?? null),
                    'sensor_limit' => $limit($rated, $branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcThrshldOvrAlm'] ?? null),
                    'sensor_current' => $branch['LIEBERT-GP-PDU-MIB::lgpPduRbEntryEcHundredths'] / 100,
                ]));
            }
        }

        return $sensors;
    }
}
