<?php

/**
 * Tachyon.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @copyright  2024 Martin Kukal
 * @author     Martin Kukal <martin@kukal.cz>
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessDistanceDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRateDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\Mac;
use SnmpQuery;

class Tachyon extends OS implements
    WirelessClientsDiscovery,
    WirelessFrequencyDiscovery,
    WirelessPowerDiscovery,
    WirelessRssiDiscovery,
    WirelessSnrDiscovery,
    WirelessRateDiscovery,
    WirelessDistanceDiscovery
{
    /**
     * Discover wireless clients.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessClients(): array
    {
        $sensors = [];
        $oid = '.1.3.6.1.4.1.57344.1.2.5.0';

        $sensors[] = new WirelessSensor(
            WirelessSensorType::Clients,
            $this->getDeviceId(),
            $oid,
            'tachyon-clients',
            1,
            'Clients',
            null,
            1,
            1
        );

        return $sensors;
    }

    /**
     * Discover wireless frequency.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessFrequency(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessRadioTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessRadioFrequency'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Frequency,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.2.1.5.$index",
                    'tachyon-freq',
                    $index,
                    'Frequency',
                    null,
                    1,
                    1
                );
            }
        }

        return $sensors;
    }

    /**
     * Discover wireless TX power.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessPower(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessRadioTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessRadioTxPower'])) {
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Power,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.2.1.3.$index",
                    'tachyon-tx-power',
                    $index,
                    'TX Power',
                    null,
                    1,
                    1
                );
            }
        }

        return $sensors;
    }

    /**
     * Discover wireless RX RSSI.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRssi(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessPeersTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessPeerRxPower'])) {
                $mac = $entry['TACHYON-MIB::wirelessPeerMac'];
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rssi,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.6.1.6.$index",
                    'tachyon-rx-rssi',
                    $index,
                    "RX ($mac)",
                    null,
                    1,
                    1
                );
            }
        }

        return $sensors;
    }

    /**
     * Discover wireless TX/RX rates.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessRate(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessPeersTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessPeerTxRate'])) {
                $mac = $entry['TACHYON-MIB::wirelessPeerMac'];
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rate,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.6.1.7.$index",
                    'tachyon-tx-rate',
                    $index,
                    "TX ($mac)",
                    null,
                    1000000,
                    1
                );
            }
            if (! empty($entry['TACHYON-MIB::wirelessPeerRxRate'])) {
                $mac = $entry['TACHYON-MIB::wirelessPeerMac'];
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Rate,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.6.1.9.$index",
                    'tachyon-rx-rate',
                    $index,
                    "RX ($mac)",
                    null,
                    1000000,
                    1
                );
            }
        }

        return $sensors;
    }

    /**
     * Discover wireless link distance.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessDistance(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessPeersTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessPeerLinkDistance'])) {
                $mac = $entry['TACHYON-MIB::wirelessPeerMac'];
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Distance,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.6.1.13.$index",
                    'tachyon-distance',
                    $index,
                    "Sta ($mac)",
                    null,
                    1,
                    1000
                );
            }
        }

        return $sensors;
    }

    /**
     * Discover wireless SNR.
     * Returns an array of LibreNMS\Device\Sensor objects that have been discovered.
     *
     * @return WirelessSensor[]
     */
    public function discoverWirelessSnr(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->numericIndex()->walk('TACHYON-MIB::wirelessPeersTable')->valuesByIndex();

        foreach ($data as $index => $entry) {
            if (! empty($entry['TACHYON-MIB::wirelessPeerSnr'])) {
                $mac = $entry['TACHYON-MIB::wirelessPeerMac'];
                $sensors[] = new WirelessSensor(
                    WirelessSensorType::Snr,
                    $this->getDeviceId(),
                    ".1.3.6.1.4.1.57344.1.2.6.1.8.$index",
                    'tachyon-snr',
                    $index,
                    "SNR ($mac)",
                    null,
                    1,
                    1
                );
            }
        }

        return $sensors;
    }

    protected function discoverPortRows(): array
    {
        return $this->withWirelessPeerPorts(parent::discoverPortRows());
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        return $this->withWirelessPeerPorts(parent::pollPortRows($knownPorts, $selected));
    }

    private function withWirelessPeerPorts(array $ports): array
    {
        $peerPorts = SnmpQuery::walk('TACHYON-MIB::wirelessPeersTable')->throwIfFailed()
            ->mapTable(function (array $row, string ...$indexes) {
                $index = 1000 + (int) filter_var(implode('', $indexes), FILTER_SANITIZE_NUMBER_INT);
                $status = ($row['TACHYON-MIB::wirelessPeerLinkUptime'] ?? 0) > 0 ? 'up' : 'down';

                return ['ifIndex' => $index] + $this->mapPortFields($row, [
                    'ifName' => 'TACHYON-MIB::wirelessPeerName',
                    'ifDescr' => 'TACHYON-MIB::wirelessPeerName',
                    'ifInOctets' => 'TACHYON-MIB::wirelessPeerRxBytes',
                    'ifOutOctets' => 'TACHYON-MIB::wirelessPeerTxBytes',
                    'ifInUcastPkts' => 'TACHYON-MIB::wirelessPeerRxPackets',
                    'ifOutUcastPkts' => 'TACHYON-MIB::wirelessPeerTxPackets',
                ]) + [
                    'ifType' => 'ieee80211',
                    'ifSpeed' => ($row['TACHYON-MIB::wirelessPeerTxRate'] ?? 0) * 1000000,
                    'ifPhysAddress' => Mac::parseSnmp($row['TACHYON-MIB::wirelessPeerMac'] ?? '')->hex(),
                    'ifOperStatus' => $status,
                    'ifAdminStatus' => $status,
                ];
            })->all();

        return array_values(array_column([...$ports, ...$peerPorts], null, 'ifIndex'));
    }
}
