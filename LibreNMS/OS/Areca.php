<?php

/**
 * Areca.php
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
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Areca extends OS implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); //yaml

        // Sometimes firmware outputs serial as hex-string
        if ($device->serial) {
            $device->serial = StringHelpers::decodeSnmpHexText($device->serial);
        }
    }

    /**
     * In PHP because there is no MIB for the older SATA controllers.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('hard-disks', SensorType::Temperature)]
    protected function discoverHardDiskSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::numeric()->walk('.1.3.6.1.4.1.18928.1.1.2.14.1.2')->throwIfConnectionError()->values() as $oid => $temperature) {
            if (! is_numeric($temperature) || $temperature == -128) { // -128 is not measured or not present
                continue;
            }

            $disk = Str::afterLast($oid, '.');

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => $oid,
                'sensor_index' => Str::padLeft($disk, 2, '0'), // the controller temperatures use the plain index
                'sensor_type' => 'areca',
                'sensor_descr' => "Hard disk $disk",
                'sensor_current' => $temperature,
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
            ]));
        }

        return $sensors;
    }
}
