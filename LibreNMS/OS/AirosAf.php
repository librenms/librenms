<?php

/**
 * AirosAf.php
 *
 * Ubiquiti AirFiber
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
 * @copyright  2017 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessDistanceDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\OS;
use LibreNMS\Ports\IfMibRow;
use SnmpQuery;

class AirosAf extends OS implements
    OSDiscovery,
    WirelessFrequencyDiscovery,
    WirelessPowerDiscovery,
    WirelessDistanceDiscovery,
    WirelessRateDiscovery
{
    /**
     * Discover wireless distance.  This is in Kilometers. Type is distance.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[] Sensors
     */
    public function discoverWirelessDistance(): array
    {
        $oid = '.1.3.6.1.4.1.41112.1.3.2.1.4.1'; // UBNT-AirFIBER-MIB::radioLinkDistM.1

        return [
            new WirelessSensor(WirelessSensorType::Distance, $this->getDeviceId(), $oid, 'airos-af', 1, 'Distance', null, 1, 1000),
        ];
    }

    /**
     * Discover wireless frequency.  This is in GHz. Type is frequency.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[] Sensors
     */
    public function discoverWirelessFrequency(): array
    {
        $tx_oid = '.1.3.6.1.4.1.41112.1.3.1.1.5.1'; // UBNT-AirFIBER-MIB::txFrequency.1
        $rx_oid = '.1.3.6.1.4.1.41112.1.3.1.1.6.1'; // UBNT-AirFIBER-MIB::rxFrequency.1

        return [
            new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                $tx_oid,
                'airos-af-tx',
                1,
                'Tx Frequency'
            ),
            new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                $rx_oid,
                'airos-af-rx',
                1,
                'Rx Frequency'
            ),
        ];
    }

    /**
     * Discover wireless tx or rx power. This is in dBm. Type is power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $tx_oid = '.1.3.6.1.4.1.41112.1.3.1.1.9.1'; // UBNT-AirFIBER-MIB::txPower.1
        $rx0_oid = '.1.3.6.1.4.1.41112.1.3.2.1.11.1'; // UBNT-AirFIBER-MIB::rxPower0.1
        $rx1_oid = '.1.3.6.1.4.1.41112.1.3.2.1.14.1'; // UBNT-AirFIBER-MIB::rxPower1.1

        return [
            new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), $tx_oid, 'airos-af-tx', 1, 'Tx Power'),
            new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), $rx0_oid, 'airos-af-rx', 0, 'Rx Chain 0 Power'),
            new WirelessSensor(WirelessSensorType::Power, $this->getDeviceId(), $rx1_oid, 'airos-af-rx', 1, 'Rx Chain 1 Power'),
        ];
    }

    /**
     * Discover wireless rate. This is in Mbps. Type is rate.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $tx_oid = '.1.3.6.1.4.1.41112.1.3.2.1.6.1'; // UBNT-AirFIBER-MIB::txCapacity.1
        $rx_oid = '.1.3.6.1.4.1.41112.1.3.2.1.5.1'; // UBNT-AirFIBER-MIB::rxCapacity.1

        return [
            new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), $tx_oid, 'airos-tx', 1, 'Tx Capacity'),
            new WirelessSensor(WirelessSensorType::Rate, $this->getDeviceId(), $rx_oid, 'airos-rx', 1, 'Rx Capacity'),
        ];
    }

    protected function discoverPortRows(): array
    {
        return $this->withRadioStats(parent::discoverPortRows(), ['UBNT-AirFIBER-MIB::rxOctetsOK']);
    }

    protected function pollPortRows(Collection $ports, bool $selected): array
    {
        return $this->withRadioStats(parent::pollPortRows($ports, $selected), 'UBNT-AirFIBER-MIB::airFiberStatisticsEntry');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  string|list<string>  $oids
     * @return array<int, array<string, mixed>>
     */
    private function withRadioStats(array $rows, string|array $oids): array
    {
        $radio = SnmpQuery::walk($oids)->throwIfFailed()->valuesByIndex()[1] ?? [];
        if (isset($radio['UBNT-AirFIBER-MIB::rxOctetsOK'])) {
            foreach ($rows as &$row) {
                if (($row['ifDescr'] ?? '') === 'eth0') {
                    $row = ['ifOperStatus' => 'up'] + IfMibRow::map($radio, [
                        'ifHCInOctets' => 'UBNT-AirFIBER-MIB::rxOctetsOK',
                        'ifHCOutOctets' => 'UBNT-AirFIBER-MIB::txOctetsOK',
                        'ifInErrors' => 'UBNT-AirFIBER-MIB::rxErroredFrames',
                        'ifOutErrors' => 'UBNT-AirFIBER-MIB::txErroredFrames',
                        'ifInBroadcastPkts' => 'UBNT-AirFIBER-MIB::rxValidBroadcastFrames',
                        'ifOutBroadcastPkts' => 'UBNT-AirFIBER-MIB::txValidBroadcastFrames',
                        'ifInMulticastPkts' => 'UBNT-AirFIBER-MIB::rxValidMulticastFrames',
                        'ifOutMulticastPkts' => 'UBNT-AirFIBER-MIB::txValidMulticastFrames',
                        'ifInUcastPkts' => 'UBNT-AirFIBER-MIB::rxValidUnicastFrames',
                        'ifOutUcastPkts' => 'UBNT-AirFIBER-MIB::txValidUnicastFrames',
                    ]) + $row;
                }
            }
        }

        return $rows;
    }
}
