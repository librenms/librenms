<?php

/**
 * Junose.php
 *
 * -Description-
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
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use SnmpQuery;

class Junose extends \LibreNMS\OS
{
    public function discoverOS(Device $device): void
    {
        if (is_string($device->sysDescr) && strpos($device->sysDescr, 'olive')) {
            $device->hardware = 'Olive';

            return;
        }

        $junose_hardware = SnmpQuery::mibs(['Juniper-Products-MIB'])->translate($device->sysObjectID);
        $device->hardware = $this->rewriteHardware($junose_hardware) ?: null;

        $junose_version = SnmpQuery::get('Juniper-System-MIB::juniSystemSwVersion.0')->value();
        preg_match('/\((.*)\)/', (string) $junose_version, $matches);
        $device->version = $matches[1] ?? null;
        preg_match('/\[(.*)]/', (string) $junose_version, $matches);
        $device->features = $matches[1] ?? null;
    }

    /**
     * In PHP because the description is in the ENTITY-MIB row that juniSystemTempPhysicalIndex points to.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('temperature', SensorType::Temperature)]
    protected function discoverTemperatureSensors(): Collection
    {
        $sensors = new Collection;
        $rows = SnmpQuery::walk('Juniper-System-MIB::juniSystemTempTable')->throwIfConnectionError()->valuesByIndex();
        $descriptions = SnmpQuery::walk('ENTITY-MIB::entPhysicalDescr')->pluck();

        foreach ($rows as $index => $row) {
            $temperature = $row['Juniper-System-MIB::juniSystemTempValue'] ?? 0;
            if ($temperature <= 0) {
                continue;
            }

            $description = $descriptions[$row['Juniper-System-MIB::juniSystemTempPhysicalIndex'] ?? 0] ?? '';

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => ".1.3.6.1.4.1.4874.2.2.2.1.9.4.1.3.$index",
                'sensor_index' => $index,
                'sensor_type' => 'junose',
                // "Juniper ERX-1440 temperature sensor on ..."
                'sensor_descr' => trim((string) preg_replace('/^Juniper [0-9a-zA-Z\-]+|temperature sensor on/', '', $description)),
                'sensor_current' => $temperature,
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        return $sensors;
    }

    private function rewriteHardware(string $hardware): string
    {
        $rewrite_junose_hardware = [
            'Juniper-Products-MIB::' => 'Juniper ',
            'juniErx1400' => 'ERX-1400',
            'juniErx700' => 'ERX-700',
            'juniErx1440' => 'ERX-1440',
            'juniErx705' => 'ERX-705',
            'juniErx310' => 'ERX-310',
            'juniE320' => 'E320',
            'juniE120' => 'E120',
            'juniSsx1400' => 'SSX-1400',
            'juniSsx700' => 'SSX-700',
            'juniSsx1440' => 'SSX-1440',
        ];

        return str_replace(array_keys($rewrite_junose_hardware), array_values($rewrite_junose_hardware), $hardware);
    }
}
