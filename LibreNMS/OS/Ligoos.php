<?php

/**
 * Ligoos.php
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
 * @copyright  2025 Peca Nesovanovic
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessNoiseFloorDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessQualityDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Ligoos extends OS implements
    WirelessClientsDiscovery,
    WirelessFrequencyDiscovery,
    WirelessNoiseFloorDiscovery,
    WirelessQualityDiscovery
{
    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessClients(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->walk('LIGO-WIRELESS-MIB::ligoWiIfConfTable')->table(1);

        foreach ($data as $index => $entry) {
            $freq = $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'] ? substr((string) $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'], 0, 1) . 'G' : 'SSID';
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.32750.3.10.1.2.1.1.16.' . $index,
                'ligoos',
                $index,
                "$freq: " . $entry['LIGO-WIRELESS-MIB::ligoWiIfESSID'],
                $entry['LIGO-WIRELESS-MIB::ligoWiIfAssocNodeCount']
            );
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessFrequency(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->walk('LIGO-WIRELESS-MIB::ligoWiIfConfTable')->table(1);

        foreach ($data as $index => $entry) {
            $freq = substr((string) $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'], 0, 1) . 'G';
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.32750.3.10.1.2.1.1.6.' . $index,
                'ligoos',
                $index,
                "$freq: " . $entry['LIGO-WIRELESS-MIB::ligoWiIfESSID'],
                $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency']
            );
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessNoiseFloor(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->walk('LIGO-WIRELESS-MIB::ligoWiIfConfTable')->table(1);

        foreach ($data as $index => $entry) {
            $freq = $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'] ? substr((string) $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'], 0, 1) . 'G' : 'SSID';
            $sensors[] = new WirelessSensor(
                WirelessSensorType::NoiseFloor,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.32750.3.10.1.2.1.1.15.' . $index,
                'ligoos',
                $index,
                "$freq: " . $entry['LIGO-WIRELESS-MIB::ligoWiIfESSID'],
                $entry['LIGO-WIRELESS-MIB::ligoWiIfNoiseLevel']
            );
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessQuality(): array
    {
        $sensors = [];
        $data = SnmpQuery::cache()->walk('LIGO-WIRELESS-MIB::ligoWiIfConfTable')->table(1);

        foreach ($data as $index => $entry) {
            $freq = $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'] ? substr((string) $entry['LIGO-WIRELESS-MIB::ligoWiIfFrequency'], 0, 1) . 'G' : 'SSID';
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Quality,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.32750.3.10.1.2.1.1.12.' . $index,
                'ligoos',
                $index,
                "$freq: " . $entry['LIGO-WIRELESS-MIB::ligoWiIfESSID'],
                $entry['LIGO-WIRELESS-MIB::ligoWiIfLinkQuality']
            );
        }

        return $sensors;
    }
}
