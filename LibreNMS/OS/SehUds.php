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
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class SehUds extends OS
{
    /**
     * One sensor per attached USB device, the value is the physical port it is plugged into.
     * The name of that port is in the row of the port, YAML cannot look up a row by a value.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('usb-devices', SensorType::State)]
    protected function discoverUsbDeviceSensors(): Collection
    {
        $owners = SnmpQuery::numericIndex()->walk('SEH-PSRV-MIB::utnPortUsbOwn')->throwIfConnectionError()->pluck('SEH-PSRV-MIB::utnPortUsbOwn');

        if ($owners !== []) {
            $indexPrefix = 'utnPortIndex';
            $portOid = '.1.3.6.1.4.1.1229.2.50.2.1.27';
            $ports = SnmpQuery::numericIndex()->walk('SEH-PSRV-MIB::utnPortSlot')->throwIfConnectionError()->pluck('SEH-PSRV-MIB::utnPortSlot');
            $portNames = SnmpQuery::numericIndex()->walk('SEH-PSRV-MIB::utnPortTag')->pluck('SEH-PSRV-MIB::utnPortTag');
        } else {
            // sehMIB 2.x (firmware 20.2+) is not included: utnDevOwn, utnDevPort, utnPortDescr and utnPortTag
            $owners = SnmpQuery::numeric()->walk('.1.3.6.1.4.1.1229.5.20.2.1.7')->throwIfConnectionError()->pluck('.1.3.6.1.4.1.1229.5.20.2.1.7');
            if ($owners === []) {
                return new Collection;
            }

            $indexPrefix = 'utnDevIndex';
            $portOid = '.1.3.6.1.4.1.1229.5.20.2.1.8';
            $ports = SnmpQuery::numeric()->walk($portOid)->throwIfConnectionError()->pluck($portOid);
            // ports without a tag use their description
            $portNames = array_replace(
                SnmpQuery::numeric()->walk('.1.3.6.1.4.1.1229.5.10.2.1.12')->pluck('.1.3.6.1.4.1.1229.5.10.2.1.12'),
                array_filter(SnmpQuery::numeric()->walk('.1.3.6.1.4.1.1229.5.10.2.1.10')->pluck('.1.3.6.1.4.1.1229.5.10.2.1.10')),
            );
        }

        $sensors = new Collection;
        foreach ($owners as $index => $owner) {
            $port = $ports[$index] ?? null;
            if ($owner === '' || $owner === '-' || empty($port)) {
                continue;
            }

            // indexes of the 1.x table end in .0
            $portName = $portNames["$port.0"] ?? $portNames[$port] ?? '';

            $sensors->push(new Sensor([
                'sensor_class' => SensorType::State->value,
                'sensor_oid' => "$portOid.$index",
                'sensor_index' => "$indexPrefix.$index",
                'sensor_type' => 'utnPortUsbSlot',
                'sensor_descr' => "Port $port: " . ($portName === '' ? $owner : "$portName - $owner"),
                'group' => 'USB Port',
                'sensor_current' => Number::cast($port),
            ])->withStates([
                StateTranslation::define('no device', 0, Severity::Unknown),
                // the largest model has 20 ports
                ...array_map(fn (int $port): StateTranslation => StateTranslation::define('connected', $port, Severity::Ok), range(1, 32)),
            ]));
        }

        return $sensors;
    }
}
