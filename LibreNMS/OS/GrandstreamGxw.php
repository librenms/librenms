<?php

/**
 * GrandstreamGxw.php
 *
 * Grandstream GXW analog telephone gateways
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
use App\Models\StateTranslation;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class GrandstreamGxw extends OS
{
    /**
     * Hook and registration status of the ports.
     * Not a table, the MIB has an object for each port (hookStatus1.0.0, hookStatus2.0.0), yaml would need an item for each.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('port-status', SensorType::State)]
    protected function discoverPortStatusSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::numeric()->walk('GS-GXW42XX-MIB::hookStatus')->throwIfConnectionError()->pluck('.1.3.6.1.4.1.42397.1.1.2.1') as $index => $status) {
            $port = Str::before($index, '.');
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.42397.1.1.2.1.$index",
                'sensor_index' => "hookStatus$port",
                'sensor_type' => 'hookStatus',
                'sensor_descr' => "Port $port Hook Status",
                'sensor_current' => ['On Hook' => 0, 'Off Hook' => 1][$status] ?? Number::extract($status),
                'group' => 'Hook',
            ])->withStates([
                StateTranslation::define('On Hook', 0, Severity::Ok),
                StateTranslation::define('Off Hook', 1, Severity::Ok),
            ]));
        }

        foreach (SnmpQuery::numeric()->walk('GS-GXW42XX-MIB::regStatus')->throwIfConnectionError()->pluck('.1.3.6.1.4.1.42397.1.1.2.2') as $index => $status) {
            $port = Str::before($index, '.');
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.42397.1.1.2.2.$index",
                'sensor_index' => "regStatus$port",
                'sensor_type' => 'regStatus',
                'sensor_descr' => "Port $port Reg Status",
                'sensor_current' => ['Registered' => 0, 'Not Registered' => 1][$status] ?? Number::extract($status),
                'group' => 'Registration',
            ])->withStates([
                StateTranslation::define('Registered', 0, Severity::Ok),
                StateTranslation::define('Not Registered', 1, Severity::Error),
            ]));
        }

        return $sensors;
    }
}
