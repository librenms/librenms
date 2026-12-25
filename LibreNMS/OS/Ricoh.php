<?php

/**
 * Ricoh.php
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
use LibreNMS\OS\Shared\Printer;
use SnmpQuery;

class Ricoh extends Printer
{
    /**
     * RicohPrivateMIB::ricohEngCounterEntry, there is no Ricoh MIB to use names
     */
    private const string COUNTER_ENTRY = '.1.3.6.1.4.1.367.3.2.1.2.19.5.1';

    /**
     * The columns of ricohEngCounterEntry that are used
     */
    private const array COLUMNS = [
        2 => 'type', // ricohEngCounterType
        5 => 'name', // ricohEngCounterName
        9 => 'value', // ricohEngCounterValue
    ];

    /**
     * The ricohEngCounterType of the counters to discover. The rows of the table differ between models
     * and a type can be in more than one row, so the type is the index of the sensor.
     */
    private const array COUNTER_TYPES = [
        201, // Copy: Black & White
        202, // Copy: Single/Two-color
        203, // Copy: Full Color
        301, // FAX: Black & White
        401, // Print: Black & White
        402, // Print: Single/Two-color
        403, // Print: Full Color
        701, // Printed sides in duplex
        3000, // Scanned pages
    ];

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ricoh', SensorType::Count)]
    protected function discoverEngineCounters(): Collection
    {
        $data = SnmpQuery::numeric()->walk(
            array_map(fn (int $column): string => self::COUNTER_ENTRY . ".$column", array_keys(self::COLUMNS))
        )->throwIfConnectionError()->values();

        $rows = [];
        foreach ($data as $oid => $value) {
            $oid = '.' . ltrim((string) $oid, '.');
            if (! str_starts_with($oid, self::COUNTER_ENTRY . '.')) {
                continue;
            }

            [$column, $index] = explode('.', substr($oid, strlen(self::COUNTER_ENTRY) + 1), 2);
            if (isset(self::COLUMNS[(int) $column])) {
                $rows[$index][self::COLUMNS[(int) $column]] = $value;
            }
        }

        $sensors = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $type = (int) ($row['type'] ?? 0);
            if (! in_array($type, self::COUNTER_TYPES, true) || isset($seen[$type])) {
                continue;
            }

            // only the first row of a type is used, so the row of a sensor does not change
            $seen[$type] = true;
            $value = $row['value'] ?? null;

            // a counter at 0 is usually a function the model or its options do not have
            if (! is_numeric($value) || $value <= 0) {
                continue;
            }

            $sensors[] = new Sensor([
                'sensor_class' => 'count',
                'sensor_oid' => self::COUNTER_ENTRY . ".9.$index",
                'sensor_index' => "ricohEngCounter.$type",
                'sensor_type' => 'ricoh',
                'sensor_descr' => trim((string) ($row['name'] ?? "Counter $type")),
                'sensor_current' => $value,
            ]);
        }

        return new Collection($sensors);
    }
}
