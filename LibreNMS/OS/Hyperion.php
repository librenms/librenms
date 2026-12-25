<?php

/**
 * Hyperion.php
 *
 * Bitstream Hyperion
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

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\NeighborParser;
use LibreNMS\Enum\LldpPortIdSubtype;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Util\Mac;
use LibreNMS\Util\Number;
use SnmpQuery;

class Hyperion extends OS
{
    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('ddmi', SensorType::Current, SensorType::Dbm, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverDdmiSensors(): Collection
    {
        $sensors = new Collection;
        $table = SnmpQuery::walk('MIB-DDMI::ddmiStatusInterfaceTable')->throwIfConnectionError()->table(1);

        foreach ($table as $index => $entry) {
            if (! in_array($entry['MIB-DDMI::ddmiStatusInterfaceA0SfpDetected'] ?? null, [1, '1', 'true'], true)) {
                continue;
            }

            $portNumber = $entry['MIB-DDMI::ddmiStatusInterfaceIfIndex'] ?? $index;
            $ifIndex = (int) $portNumber + 1000000;
            $portLabel = PortCache::getByIfIndex($ifIndex, $this->getDeviceId())?->ifDescr ?: "Port $portNumber";

            $metrics = [
                [SensorType::Current, 1013, 'ddmiStatusInterfaceA2CurrentTxBias', "ddmiStatusInterfaceA2CurrentTxBias.$index", "$portLabel SFP current", null, 1000, 'TxBias'],
                [SensorType::Dbm, 1018, 'ddmiStatusInterfaceA2CurrentTxPower', "ddmiStatusInterfaceA2CurrentTxPower.$index", 'TX Power', $portLabel, 1, 'TxPower'],
                [SensorType::Dbm, 1023, 'ddmiStatusInterfaceA2CurrentRxPower', "ddmiStatusInterfaceA2CurrentRxPower.$index", 'RX Power', $portLabel, 1, 'RxPower'],
                [SensorType::Temperature, 1003, 'ddmiStatusInterfaceA2CurrentTemperature', "ddmiStatusInterfaceA2CurrentTemperature.$index", $portLabel, 'Optic Module Temperature', 1, 'Temperature'],
                [SensorType::Voltage, 1008, 'ddmiStatusInterfaceA2CurrentVoltage', "ddmiVoltage.$index", "$portLabel SFP Voltage", null, 1, 'Voltage'],
            ];

            $scaleLimit = fn (string $limitOid, int $divisor): int|float|null => preg_match('/-?\d*\.?\d+/', (string) ($entry["MIB-DDMI::$limitOid"] ?? ''), $m)
                ? Number::cast((float) $m[0] / $divisor)
                : null;

            foreach ($metrics as [$type, $oidCol, $valueCol, $sensorIndex, $descr, $group, $divisor, $limitPrefix]) {
                if (! preg_match('/-?\d*\.?\d+/', (string) ($entry["MIB-DDMI::$valueCol"] ?? ''), $m)) {
                    continue;
                }

                $sensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => $type->value,
                    'sensor_oid' => ".1.3.6.1.4.1.19829.1.121.1.3.2.1.$oidCol.$index",
                    'sensor_index' => $sensorIndex,
                    'sensor_type' => 'hyperion',
                    'sensor_descr' => $descr,
                    'group' => $group,
                    'sensor_divisor' => $divisor,
                    'sensor_multiplier' => 1,
                    'sensor_limit_low' => $scaleLimit("ddmiStatusInterfaceA2{$limitPrefix}LowAlarmThreshold", $divisor),
                    'sensor_limit_low_warn' => $scaleLimit("ddmiStatusInterfaceA2{$limitPrefix}LowWarnThreshold", $divisor),
                    'sensor_limit_warn' => $scaleLimit("ddmiStatusInterfaceA2{$limitPrefix}HighWarnThreshold", $divisor),
                    'sensor_limit' => $scaleLimit("ddmiStatusInterfaceA2{$limitPrefix}HighAlarmThreshold", $divisor),
                    'sensor_current' => Number::cast((float) $m[0] / $divisor),
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                ]));
            }
        }

        return $sensors;
    }

    /**
     * @return Collection<int, Neighbor>
     */
    public function discoverNeighbors(): Collection
    {
        $neighbors = $this->discoverVendorLldpNeighbors();

        return $neighbors->isNotEmpty() ? $neighbors : parent::discoverNeighbors();
    }

    /**
     * @return Collection<int, Neighbor>
     */
    private function discoverVendorLldpNeighbors(): Collection
    {
        return SnmpQuery::walk('MIB-LLDP::lldpStatusNeighborsInformationTable')
            ->mapTable(function (array $entry, int|string|null $ifIndex = null, int|string|null $medIndex = null): ?Neighbor {
                if ($ifIndex === null || $medIndex === null) {
                    return null;
                }

                $portId = NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationPortId'] ?? ''));
                $parsedPortMac = Mac::parse($portId);
                $portMac = $parsedPortMac->isValid() && $parsedPortMac->hex() !== '000000000000' ? $parsedPortMac->hex() : null;
                $chassisId = $entry['MIB-LLDP::lldpStatusNeighborsInformationChassisId'] ?? null;

                return new Neighbor(
                    protocol: 'lldp',
                    localPortId: PortCache::getIdFromIfIndex((int) $ifIndex, $this->getDeviceId()),
                    sysName: NeighborParser::parseName((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationSystemName'] ?? '')),
                    sysDescr: NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationSystemDescription'] ?? '')),
                    chassisMac: NeighborParser::parseMac(is_scalar($chassisId) ? (string) $chassisId : null),
                    portId: $portId,
                    portIdSubtype: $portMac === null ? LldpPortIdSubtype::InterfaceName : LldpPortIdSubtype::MacAddress,
                    portDescr: NeighborParser::parseText((string) ($entry['MIB-LLDP::lldpStatusNeighborsInformationPortDescription'] ?? '')),
                    portMac: $portMac,
                );
            })->filter()->values();
    }
}
