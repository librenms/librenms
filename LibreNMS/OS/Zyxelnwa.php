<?php

/*
 * LibreNMS
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.  Please see LICENSE.txt at the top level of
 * the source code distribution for details.
 *
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2017 Thomas GAGNIERE
 * @author     Thomas GAGNIERE <tgagniere@reseau-concept.com>
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessFrequencyDiscovery;
use LibreNMS\Interfaces\Polling\Sensors\WirelessFrequencyPolling;
use LibreNMS\OS\Shared\Zyxel;

class Zyxelnwa extends Zyxel implements OSDiscovery, WirelessClientsDiscovery, WirelessFrequencyDiscovery, WirelessFrequencyPolling
{
    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessClients(): array
    {
        $sensors = [];
        $base_oid = '.1.3.6.1.4.1.890.1.15.3.5.1.1.2.'; // ZYXEL-ES-WIRELESS::wlanStationCount

        foreach ($this->getWlanRadioTable() as $index => $row) {
            $radio = $this->getRadioName($row['ZYXEL-ES-WIRELESS::wlanMode']);
            $sensors[] = new WirelessSensor(WirelessSensorType::Clients, $this->getDeviceId(), $base_oid . $index, 'zyxelnwa', $index, $radio, $row['ZYXEL-ES-WIRELESS::wlanStationCount']);
        }

        $total = \SnmpQuery::get('ZYXEL-ES-WIRELESS::wlanTotalStationCount.0')->value();
        if ($total !== '') {
            $sensors[] = new WirelessSensor(WirelessSensorType::Clients, $this->getDeviceId(), '.1.3.6.1.4.1.890.1.15.3.5.15.0', 'zyxelnwa', 'total', 'Total', (int) $total);
        }

        return $sensors;
    }

    /**
     * @return WirelessSensor[]
     */
    public function discoverWirelessFrequency(): array
    {
        $sensors = [];
        $base_oid = '.1.3.6.1.4.1.890.1.15.3.5.1.1.1.'; // ZYXEL-ES-WIRELESS::wlanCurrentChannel

        foreach ($this->getWlanRadioTable() as $index => $row) {
            $radio = $this->getRadioName($row['ZYXEL-ES-WIRELESS::wlanMode']);
            $sensors[] = new WirelessSensor(WirelessSensorType::Frequency, $this->getDeviceId(), $base_oid . $index, 'zyxelnwa', $index, $radio, $this->getRadioFrequency($row));
        }

        return $sensors;
    }

    public function pollWirelessFrequency(array $sensors): array
    {
        $radios = $this->getWlanRadioTable();
        $data = [];

        foreach ($sensors as $sensor) {
            if (isset($radios[$sensor['sensor_index']])) {
                $data[$sensor['sensor_id']] = $this->getRadioFrequency($radios[$sensor['sensor_index']]);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function getRadioFrequency(array $row): int
    {
        $channel = (int) $row['ZYXEL-ES-WIRELESS::wlanCurrentChannel'];

        if ($row['ZYXEL-ES-WIRELESS::wlanMode'] !== '3') {
            return WirelessSensor::channelToFrequency($channel);
        }

        return match ($channel) {
            0 => 0, // radio disabled
            51 => 6255, // the MIB numbers channels 61 and 65 as 51 and 55
            55 => 6275,
            default => 5950 + $channel * 5,
        };
    }

    private function getRadioName($value): string
    {
        return match ($value) {
            '1' => '2.4GHz',
            '2' => '5GHz',
            '3' => '6GHz',
            default => 'Unknown',
        };
    }

    private function getWlanRadioTable()
    {
        return \SnmpQuery::cache()
            ->walk('ZYXEL-ES-WIRELESS::wlanRadioTable')
            ->table(1);
    }
}
