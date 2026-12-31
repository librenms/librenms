<?php

/**
 * ArrisC4.php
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
 * @copyright  2016 Neil Lathwood
 * @author     Neil Lathwood <neil@lathwood.co.uk>
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class ArrisC4 extends OS implements OSDiscovery
{
    public function discoverOS(Device $device): void
    {
        $device = $this->getDevice();

        preg_match("/(CMTS|CER)_V([\d.]+),/", (string) $device->sysDescr, $match);
        $device->version = $match[2];

        switch ($device->sysObjectID) {
            case '.1.3.6.1.4.1.4998.2.1':
                $device->hardware = 'C4';
                break;
            case '.1.3.6.1.4.1.4998.2.2':
                $device->hardware = 'C4c';
                break;
            case '.1.3.6.1.4.1.4115.1.9.1':
                $device->hardware = 'E6000';
                break;
        }
    }

    /**
     * Named after the port in the database, its alias may be set by the user
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('upstream-snr', SensorType::Snr)]
    protected function discoverUpstreamSnr(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::displayHints(false)->walk('DOCS-IF-MIB::docsIfSigQSignalNoise')->throwIfConnectionError()->pluck() as $ifIndex => $value) {
            $port = PortCache::getByIfIndex($ifIndex, $this->getDevice());

            if (! is_numeric($value) || ! preg_match('/.0$/', (string) $port?->ifName)) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::Snr->value,
                'sensor_oid' => ".1.3.6.1.2.1.10.127.1.1.4.1.5.$ifIndex",
                'sensor_index' => "docsIfSigQSignalNoise.$ifIndex",
                'sensor_type' => 'cmts',
                'sensor_descr' => "Channel $port->ifAlias - $port->ifName",
                'sensor_divisor' => 10,
                // null limits are guessed again when the user resets custom limits
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
                'sensor_current' => $value / 10,
            ]));
        }

        return $sensors;
    }
}
