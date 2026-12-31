<?php

declare(strict_types=1);

/**
 * Netapp.php
 *
 * NetApp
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

class Netapp extends OS
{
    /**
     * A shelf reports all its temperatures in one string, the second part of the index is the position
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('shelf-temperature', SensorType::Temperature)]
    protected function discoverShelfTemperatureSensors(): Collection
    {
        $sensors = new Collection;

        $shelves = SnmpQuery::walk('NETAPP-MIB::enclTempSensorsCurrentTemp')->throwIfConnectionError()->pluck();
        if ($shelves === []) {
            return $sensors;
        }

        $limits = SnmpQuery::walk([
            'NETAPP-MIB::enclTempSensorsUnderTempFailThr',
            'NETAPP-MIB::enclTempSensorsUnderTempWarnThr',
            'NETAPP-MIB::enclTempSensorsOverTempWarnThr',
            'NETAPP-MIB::enclTempSensorsOverTempFailThr',
        ])->table(1);

        foreach ($shelves as $shelf => $temperatures) {
            $shelfLimits = array_map($this->parseTemperatures(...), $limits[$shelf] ?? []);

            foreach ($this->parseTemperatures($temperatures) as $position => $temperature) {
                $sensors->push(new Sensor([
                    'sensor_class' => SensorType::Temperature->value,
                    'sensor_oid' => ".1.3.6.1.4.1.789.1.21.1.2.1.25.$shelf",
                    'sensor_index' => "$shelf.$position",
                    'sensor_type' => 'netapp',
                    'sensor_descr' => 'Temp Sensor',
                    'sensor_current' => $temperature,
                    'sensor_limit_low' => $shelfLimits['NETAPP-MIB::enclTempSensorsUnderTempFailThr'][$position] ?? null,
                    'sensor_limit_low_warn' => $shelfLimits['NETAPP-MIB::enclTempSensorsUnderTempWarnThr'][$position] ?? null,
                    'sensor_limit_warn' => $shelfLimits['NETAPP-MIB::enclTempSensorsOverTempWarnThr'][$position] ?? null,
                    'sensor_limit' => $shelfLimits['NETAPP-MIB::enclTempSensorsOverTempFailThr'][$position] ?? null,
                ]));
            }
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = parent::pollSensors($sensors);

        foreach ($sensors->where('sensor_class', 'temperature')->where('sensor_type', 'netapp') as $sensor) {
            [, $position] = explode('.', (string) $sensor->sensor_index);
            $values[$sensor->sensor_id] = $this->parseTemperatures((string) ($values[$sensor->sensor_id] ?? ''))[$position] ?? null;
        }

        return array_filter($values, fn ($value): bool => $value !== null);
    }

    /**
     * The celsius values of a list like "24C (75F) ambient, 28C (82F)"
     *
     * @return list<int>
     */
    private function parseTemperatures(string $list): array
    {
        preg_match_all('/-?\d+(?=C)/', $list, $temperatures);

        return array_map(intval(...), $temperatures[0]);
    }
}
