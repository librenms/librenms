<?php

/**
 * Sharp.php
 *
 * Sharp printers
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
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
use SnmpQuery;

class Sharp extends Shared\Printer
{
    /**
     * Counters of a table without a public MIB, column 3 is the count and column 4 the name
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('sharp-counters', SensorType::Count)]
    protected function discoverCounterSensors(): Collection
    {
        $sensors = new Collection;
        $rows = SnmpQuery::numeric()->walk('.1.3.6.1.4.1.2385.1.1.19.2.1')->throwIfConnectionError()->groupByIndex(3);

        foreach ($rows as $index => $row) {
            $name = $row[".1.3.6.1.4.1.2385.1.1.19.2.1.4.$index"] ?? null;
            $count = $row[".1.3.6.1.4.1.2385.1.1.19.2.1.3.$index"] ?? null;
            if ($name === null || ! is_numeric($count)) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Count->value,
                'sensor_oid' => ".1.3.6.1.4.1.2385.1.1.19.2.1.3.$index",
                'sensor_index' => $name . '.' . array_last(explode('.', $index)),
                'sensor_type' => 'sharp',
                'sensor_descr' => $name,
                'sensor_current' => $count,
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
                'group' => 'Sharp MIB',
            ]));
        }

        return $sensors;
    }
}
