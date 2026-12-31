<?php

/**
 * SehUds.php
 *
 * SEH USB device servers (myUTN, dongleserver, utnserver)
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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use SnmpQuery;

class SehUds extends OS
{
    /**
     * One sensor per USB port. The device only has a list of attached USB devices with the port they are plugged into,
     * the sensor oid is the column with these ports.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('usb-ports', SensorType::State)]
    protected function discoverUsbPortSensors(): Collection
    {
        $oid = '.1.3.6.1.4.1.1229.2.50.2.1.27'; // SEH-PSRV-MIB::utnPortSlot
        $names = SnmpQuery::walk('SEH-PSRV-MIB::utnPortTag')->throwIfConnectionError()->pluck();

        if ($names === []) { // firmware 20.2 and newer
            $oid = '.1.3.6.1.4.1.1229.5.20.2.1.8'; // SEH-PSRV2-MIB::utnDevPort
            $names = array_map(
                fn (array $port): string => $port['SEH-PSRV2-MIB::utnPortTag'] ?: $port['SEH-PSRV2-MIB::utnPortDescr'] ?? '',
                SnmpQuery::walk(['SEH-PSRV2-MIB::utnPortTag', 'SEH-PSRV2-MIB::utnPortDescr'])->throwIfConnectionError()->table(1),
            );
        }

        $usedPorts = SnmpQuery::numeric()->walk($oid)->throwIfConnectionError()->values();
        $sensors = new Collection;

        foreach ($names as $index => $name) {
            $port = (int) $index;

            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => $oid,
                'sensor_index' => $port,
                'sensor_type' => 'utnPort',
                'sensor_descr' => $name === '' ? "Port $port" : "Port $port: $name",
                'group' => 'USB Port',
                'sensor_current' => in_array($port, $usedPorts) ? 1 : 0,
            ])->withStates([
                StateTranslation::define('no device', 0, Severity::Unknown),
                StateTranslation::define('connected', 1, Severity::Ok),
            ]));
        }

        return $sensors;
    }

    /**
     * A USB port is connected when an attached USB device is plugged into it
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        [$ports, $others] = $sensors->partition('sensor_type', 'utnPort');
        $values = parent::pollSensors($others);

        foreach ($ports->groupBy('sensor_oid') as $oid => $portSensors) {
            $usedPorts = SnmpQuery::numeric()->walk($oid)->throwIfConnectionError()->values();

            foreach ($portSensors as $sensor) {
                $values[$sensor->sensor_id] = in_array($sensor->sensor_index, $usedPorts) ? 1 : 0;
            }
        }

        return $values;
    }
}
