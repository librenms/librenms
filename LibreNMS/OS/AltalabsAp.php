<?php

/**
 * AltalabsAp.php
 *
 * Alta Labs Wireless APs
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
 * @copyright  2026 Alta Labs
 * @author     Chris Buechler <chris@alta.inc>
 */

declare(strict_types=1);

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessUtilizationDiscovery;
use LibreNMS\Interfaces\Polling\Sensors\WirelessFrequencyPolling;
use LibreNMS\OS;
use SnmpQuery;

class AltalabsAp extends OS implements
    WirelessClientsDiscovery,
    WirelessFrequencyDiscovery,
    WirelessFrequencyPolling,
    WirelessUtilizationDiscovery
{
    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessClients(): array
    {
        $vaps = SnmpQuery::walk([
            'ALTA-WIRELESS-MIB::wlanVapStaCount',
            'ALTA-WIRELESS-MIB::wlanVapBand',
            'ALTA-WIRELESS-MIB::wlanVapSsid',
        ])->table(1);

        $radios = [];
        $ssids = [];
        foreach ($vaps as $index => $vap) {
            if (! is_numeric($vap['ALTA-WIRELESS-MIB::wlanVapStaCount'] ?? null)) {
                continue;
            }

            $oid = '.1.3.6.1.4.1.61802.1.1.2.1.9.' . $index;
            $count = (int) $vap['ALTA-WIRELESS-MIB::wlanVapStaCount'];

            $radio = $this->formatBand($vap['ALTA-WIRELESS-MIB::wlanVapBand'] ?? null);
            $radios[$radio]['oids'][] = $oid;
            $radios[$radio]['count'] = ($radios[$radio]['count'] ?? 0) + $count;

            $ssid = isset($vap['ALTA-WIRELESS-MIB::wlanVapSsid']) ? trim((string) $vap['ALTA-WIRELESS-MIB::wlanVapSsid']) : null;
            if ($ssid !== null && $ssid !== '') {
                $ssids[$ssid]['oids'][] = $oid;
                $ssids[$ssid]['count'] = ($ssids[$ssid]['count'] ?? 0) + $count;
            }
        }

        $sensors = [];
        foreach ($radios as $name => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                $data['oids'],
                'altalabs-wifi',
                $name,
                "Clients ($name)",
                $data['count']
            );
        }

        foreach ($ssids as $ssid => $data) {
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Clients,
                $this->getDeviceId(),
                $data['oids'],
                'altalabs-wifi-ssid',
                (string) $ssid,
                'SSID: ' . $ssid,
                $data['count']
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
        foreach ($this->getRadios() as $index => $radio) {
            $channel = $radio['ALTA-WIRELESS-MIB::wlanRadioChannel'] ?? null;
            if (! is_numeric($channel) || (int) $channel <= 0) {
                continue;
            }

            $band = $radio['ALTA-WIRELESS-MIB::wlanRadioBand'] ?? null;
            $name = $this->formatBand($band);
            $ifname = trim((string) ($radio['ALTA-WIRELESS-MIB::wlanRadioIfname'] ?? ''));
            $sensors[] = new WirelessSensor(
                WirelessSensorType::Frequency,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.61802.1.1.1.1.4.' . $index,
                'altalabs-wifi',
                $index,
                $ifname !== '' ? "$ifname ($name)" : "Frequency ($name)",
                $this->channelToFrequency((int) $channel, $band)
            );
        }

        return $sensors;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sensors
     * @return array<int, int>
     */
    public function pollWirelessFrequency(array $sensors): array
    {
        $radios = $this->getRadios();

        $polled = [];
        foreach ($sensors as $sensor) {
            $radio = $radios[$sensor['sensor_index']] ?? [];
            $channel = $radio['ALTA-WIRELESS-MIB::wlanRadioChannel'] ?? null;
            if (is_numeric($channel) && (int) $channel > 0) {
                $polled[(int) $sensor['sensor_id']] = $this->channelToFrequency((int) $channel, $radio['ALTA-WIRELESS-MIB::wlanRadioBand'] ?? null);
            }
        }

        return $polled;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessUtilization(): array
    {
        $sensors = [];
        foreach ($this->getRadios() as $index => $radio) {
            $utilization = $radio['ALTA-WIRELESS-MIB::wlanRadioChanUtilization'] ?? null;
            if (! is_numeric($utilization)) {
                continue;
            }

            $sensors[] = new WirelessSensor(
                WirelessSensorType::Utilization,
                $this->getDeviceId(),
                '.1.3.6.1.4.1.61802.1.1.1.1.5.' . $index,
                'altalabs-wifi',
                $index,
                'Channel Utilization (' . $this->formatBand($radio['ALTA-WIRELESS-MIB::wlanRadioBand'] ?? null) . ')',
                (int) $utilization
            );
        }

        return $sensors;
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private function getRadios(): array
    {
        return SnmpQuery::cache()->walk([
            'ALTA-WIRELESS-MIB::wlanRadioChannel',
            'ALTA-WIRELESS-MIB::wlanRadioBand',
            'ALTA-WIRELESS-MIB::wlanRadioIfname',
            'ALTA-WIRELESS-MIB::wlanRadioChanUtilization',
        ])->table(1);
    }

    private function formatBand(mixed $band): string
    {
        return match ((int) $band) {
            2 => '2.4G',
            5 => '5G',
            6 => '6G',
            default => is_numeric($band) ? "{$band}G" : 'unknown',
        };
    }

    private function channelToFrequency(int $channel, mixed $band): int
    {
        if ((int) $band === 6) {
            return $channel === 2 ? 5935 : 5950 + ($channel * 5);
        }

        return WirelessSensor::channelToFrequency($channel);
    }
}
