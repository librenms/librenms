<?php

/**
 * ifotec.inc.php
 *
 * LibreNMS os poller module for Ifotec devices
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
 * @copyright  LibreNMS contributors
 * @author     Cedric MARMONIER
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Ifotec extends OS implements OSDiscovery, TransceiverDiscovery
{
    public function discoverOS(Device $device): void
    {
        if (Str::startsWith($device->sysObjectID, '.1.3.6.1.4.1.21362.100.')) {
            $ifoSysProductIndex = snmp_get($this->getDeviceArray(), 'ifoSysProductIndex.0', '-Oqv', 'IFOTEC-SMI');

            if ($ifoSysProductIndex !== false) {
                $oids = [
                    'ifoSysSerialNumber.' . $ifoSysProductIndex,
                    'ifoSysFirmware.' . $ifoSysProductIndex,
                    'ifoSysBootloader.' . $ifoSysProductIndex,
                ];
                $data = snmp_get_multi($this->getDeviceArray(), $oids, ['-OQUs'], 'IFOTEC-SMI');

                $device->version = $data[1]['ifoSysFirmware'] . ' (Bootloader ' . $data[1]['ifoSysBootloader'] . ')';
                $device->serial = $data[1]['ifoSysSerialNumber'];
            }
        }

        // sysDecr struct = (<product_reference> . ' : ' . <product_description>) OR (<product_reference>)
        [$device->hardware] = explode(' : ', $device->sysDescr, 2);
    }

    /**
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $connectors = [2 => 'SC', 3 => 'LC', 4 => 'RJ45', 5 => 'DAC'];

        return SnmpQuery::cache()->walk('IFOTEC-SMI::ifoSFPTable')->throwIfConnectionError()
            ->mapTable(function (array $sfp, $sysIndex, $sfpIndex) use ($connectors): ?Transceiver {
                // the port name is the ifIndex
                $ifIndex = $sfp['IFOTEC-SMI::ifoSFPportName'] ?? null;
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());

                if ($portId === null || ($sfp['IFOTEC-SMI::ifoSFPisPlugged'] ?? null) != 1) {
                    return null;
                }

                return new Transceiver([
                    'port_id' => $portId,
                    'index' => "$sysIndex.$sfpIndex",
                    'entity_physical_index' => $ifIndex,
                    'connector' => $connectors[$sfp['IFOTEC-SMI::ifoSFPConnectorType'] ?? null] ?? null,
                ]);
            })->filter()->values();
    }

    /**
     * In PHP because the thresholds of some modules are invalid and must be ignored.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ifotec-sfp-power', SensorType::Dbm)]
    protected function discoverSfpPowerSensors(): Collection
    {
        return SnmpQuery::cache()->walk('IFOTEC-SMI::ifoSFPTable')->throwIfConnectionError()
            ->mapTable(fn (array $sfp, $sysIndex, $sfpIndex): array => [
                $this->sfpPowerSensor($sfp, "$sysIndex.$sfpIndex", 10, 'rx', 'Receive'),
                $this->sfpPowerSensor($sfp, "$sysIndex.$sfpIndex", 16, 'tx', 'Transmit'),
            ])->flatten()->filter()->values();
    }

    /**
     * @param  array<string, string>  $sfp
     */
    private function sfpPowerSensor(array $sfp, string $index, int $column, string $direction, string $label): ?Sensor
    {
        $prefix = "IFOTEC-SMI::ifoSFP{$direction}Power";
        $power = $sfp["{$prefix}Val"] ?? null;
        $noData = ($sfp["{$prefix}Status"] ?? 1) == 1;

        if ($noData || ! is_numeric($power) || ($direction === 'tx' && $power < -60)) {
            return null;
        }

        $limits = [
            $sfp["{$prefix}ErrThsdLow"] ?? null,
            $sfp["{$prefix}WrngThsdLow"] ?? null,
            $sfp["{$prefix}WrngThsdHigh"] ?? null,
            $sfp["{$prefix}ErrThsdHigh"] ?? null,
        ];
        $valid = $limits[0] < $limits[1] && $limits[1] < $limits[2] && $limits[2] < $limits[3];

        return new Sensor([
            'poller_type' => 'snmp',
            'sensor_class' => 'dbm',
            'sensor_oid' => ".1.3.6.1.4.1.21362.101.5.1.1.$column.$index",
            'sensor_index' => "ifoSFP{$direction}PowerVal.$index",
            'sensor_type' => 'ifotec',
            'sensor_descr' => "{$sfp['IFOTEC-SMI::ifoSFPportName']} Transceiver $label Power",
            'sensor_divisor' => 10,
            'sensor_multiplier' => 1,
            'sensor_limit_low' => $valid ? $limits[0] : null,
            'sensor_limit_low_warn' => $valid ? $limits[1] : null,
            'sensor_limit_warn' => $valid ? $limits[2] : null,
            'sensor_limit' => $valid ? $limits[3] : null,
            'sensor_current' => max($power, -60),
            'user_func' => 'ifotecOpticalPower',
            'entPhysicalIndex' => $sfp['IFOTEC-SMI::ifoSFPportName'],
            'entPhysicalIndex_measured' => 'ports',
            'group' => 'transceiver',
        ]);
    }
}
