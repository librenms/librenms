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

use Illuminate\Support\Str;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\DeviceTypeDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Liebert extends OS implements DeviceTypeDiscovery
{
    // The same agent card serves UPSes, power distribution and cooling units, and
    // lgpAgentDeviceId names the registration branch of the device it manages:
    // lgpAcProducts and lgpAcPACCProducts are the environmental families.
    private const array COOLING_PRODUCTS = [
        '.1.3.6.1.4.1.476.1.42.4.3.',
        '.1.3.6.1.4.1.476.1.42.4.12.',
    ];

    private const string FLEXIBLE = 'LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleExtendedTable';

    // The measurements the legacy liebert includes make sensors of: the measurement
    // columns of the temperature and humidity tables, and the return and supply air scalars.
    private const array TEMPERATURE_READINGS = [
        '.1.3.6.1.4.1.476.1.42.3.4.1.3.3.1.50',
        '.1.3.6.1.4.1.476.1.42.3.4.1.3.3.1.3',
        '.1.3.6.1.4.1.476.1.42.3.4.1.1.2',
        '.1.3.6.1.4.1.476.1.42.3.4.1.1.3',
    ];
    private const array HUMIDITY_READINGS = [
        '.1.3.6.1.4.1.476.1.42.3.4.2.2.3.1.50',
        '.1.3.6.1.4.1.476.1.42.3.4.2.2.3.1.3',
        '.1.3.6.1.4.1.476.1.42.3.4.2.1.2',
        '.1.3.6.1.4.1.476.1.42.3.4.2.1.3',
    ];

    // The capacity readings of the environmental state group, read by the yaml percent sensors.
    private const array CAPACITY = [
        'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateCoolingCapacity',
        'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFanCapacity',
        'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateFreeCoolingCapacity',
        'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateDehumidifyingCapacity',
        'LIEBERT-GP-ENVIRONMENTAL-MIB::lgpEnvStateHumidifyingCapacity',
    ];

    private ?bool $coolingUnit = null;

    public function discoverDeviceType(): ?string
    {
        try {
            return $this->isCoolingUnit() ? 'environment' : null;
        } catch (SnmpConnectionException) {
            return $this->getDeviceArray()['type'] ?? null; // unknown: keep the type it has
        }
    }

    /**
     * IS-UNITY cards on firmware 8.x serve no LIEBERT-GP-ENVIRONMENTAL-MIB, everything they measure
     * is in lgpFlexibleExtendedTable. Only cooling units read it: on UPS and power distribution cards
     * the same rows repeat what UPS-MIB and LIEBERT-GP-POWER-MIB report, so the table is not walked.
     *
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     * @return array<string, mixed>
     */
    protected function walkSensorYaml(array $yaml): array
    {
        if (! $this->isCoolingUnit()) {
            return parent::walkSensorYaml(array_map(fn (array $section): array => [
                'data' => array_filter($section['data'] ?? [], fn (array $item): bool => ($item['oid'] ?? null) !== self::FLEXIBLE),
            ] + $section, $yaml));
        }

        $walked = parent::walkSensorYaml($yaml);

        // Cards that serve the environmental MIB also repeat its readings in the flexible
        // table. A flexible row is skipped only where that MIB has a measurement of the same
        // kind for the legacy includes to discover: a card may serve its state objects or a
        // setpoint without one.
        $walked['liebert_env_temperature'] = $this->measures(self::TEMPERATURE_READINGS);
        $walked['liebert_env_humidity'] = $this->measures(self::HUMIDITY_READINGS);
        $walked['liebert_env_capacity'] = (int) collect(self::CAPACITY)->contains(fn (string $oid): bool => ! empty($walked[$oid]));

        // Each row carries its own number of decimals, and yaml takes a divisor. The short
        // label names a row, numbered where one reading has instances: the last part of the
        // index is the instance.
        $rows = $walked[self::FLEXIBLE] ?? [];
        $labels = $walked['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleBasicTable'] ?? [];
        $reading = fn ($index): string => substr((string) $index, 0, strrpos((string) $index, '.'));
        $instances = array_count_values(array_map($reading, array_keys($rows)));
        foreach ($rows as $index => $row) {
            $walked['liebert_flexible_divisor'][$index] = 10 ** (int) ($row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDecimalPosition'] ?? 0);

            $descr = $labels[$index]['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel']
                ?? $row['LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataDescription'] ?? $index;
            if ($instances[$reading($index)] > 1) {
                $descr .= ' ' . substr((string) $index, strlen($reading($index)) + 1);
            }
            $walked['liebert_flexible_descr'][$index] = $descr;
        }

        return $walked;
    }

    /**
     * The legacy liebert includes read no yaml data, and walking the whole yaml for them
     * would walk lgpFlexibleExtendedTable on UPS and power distribution cards too.
     *
     * @return array<string, mixed>
     */
    protected function legacySensorPreCache(bool $withYaml = false): array
    {
        return parent::legacySensorPreCache();
    }

    /**
     * Whether the agent has a numeric value under any of the columns or scalars.
     *
     * @param  list<string>  $readings
     *
     * @throws SnmpConnectionException when the device did not answer
     */
    private function measures(array $readings): int
    {
        foreach ($readings as $reading) {
            $values = SnmpQuery::numeric()->next($reading)->throwIfConnectionError()->values();
            $oid = (string) array_key_first($values);
            if (str_starts_with($oid, "$reading.") && is_numeric($values[$oid])) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * @throws SnmpConnectionException when the device did not answer: an unknown product
     *                                 is not taken for a card that is not a cooling unit
     */
    private function isCoolingUnit(): bool
    {
        return $this->coolingUnit ??= Str::startsWith(
            SnmpQuery::numeric()->get('LIEBERT-GP-AGENT-MIB::lgpAgentDeviceId.1')->throwIfConnectionError()->value(),
            self::COOLING_PRODUCTS
        );
    }
}
