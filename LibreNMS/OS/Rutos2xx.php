<?php

/**
 * Rutos2xx.php
 *
 * -Description-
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
 * @copyright  2019 Jozef Rebjak
 * @author     Jozef Rebjak <jozefrebjak@icloud.com>
 */

namespace LibreNMS\OS;

use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use SnmpQuery;

class Rutos2xx extends OS implements
    OSPolling,
    WirelessSnrDiscovery,
    WirelessRssiDiscovery
{
    public function pollOS(DataStorageInterface $datastore): void
    {
        $usage = SnmpQuery::numeric()->get([
            '.1.3.6.1.4.1.48690.2.11.0',
            '.1.3.6.1.4.1.48690.2.10.0',
            '.1.3.6.1.4.1.48690.2.2.1.25.1',
            '.1.3.6.1.4.1.48690.2.2.1.26.1',
        ])->values();

        $usage_sent = $usage['.1.3.6.1.4.1.48690.2.11.0'] ?? $usage['.1.3.6.1.4.1.48690.2.2.1.25.1'] ?? null;
        $usage_received = $usage['.1.3.6.1.4.1.48690.2.10.0'] ?? $usage['.1.3.6.1.4.1.48690.2.2.1.26.1'] ?? null;

        if (is_numeric($usage_sent) && is_numeric($usage_received)
            && $usage_sent >= 0 && $usage_received >= 0
        ) {
            $rrd_def = RrdDefinition::make()
                ->addDataset('usage_sent', 'GAUGE', 0)
                ->addDataset('usage_received', 'GAUGE', 0);

            $fields = [
                'usage_sent' => $usage_sent,
                'usage_received' => $usage_received,
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'rutos_2xx_mobileDataUsage', $tags, $fields);
            $this->enableGraph('rutos_2xx_mobileDataUsage');
        }
    }

    public function discoverWirelessSnr(): array
    {
        $values = SnmpQuery::numeric()->get([
            '.1.3.6.1.4.1.48690.2.22.0',
            '.1.3.6.1.4.1.48690.2.2.1.19.1',
        ])->values();

        $oid = ! empty($values['.1.3.6.1.4.1.48690.2.22.0'])
            ? '.1.3.6.1.4.1.48690.2.22.0'
            : (! empty($values['.1.3.6.1.4.1.48690.2.2.1.19.1'])
                ? '.1.3.6.1.4.1.48690.2.2.1.19.1'
                : null);

        if ($oid !== null) {
            return [new WirelessSensor(WirelessSensorType::Snr, $this->getDeviceId(), $oid, 'rutos-2xx', 1, 'SINR', null, -1, 1)];
        }

        return [];
    }

    public function discoverWirelessRssi(): array
    {
        $values = SnmpQuery::numeric()->get([
            '.1.3.6.1.4.1.48690.2.23.0',
            '.1.3.6.1.4.1.48690.2.2.1.20.1',
        ])->values();

        $oid = ! empty($values['.1.3.6.1.4.1.48690.2.23.0'])
            ? '.1.3.6.1.4.1.48690.2.23.0'
            : (! empty($values['.1.3.6.1.4.1.48690.2.2.1.20.1'])
                ? '.1.3.6.1.4.1.48690.2.2.1.20.1'
                : null);

        if ($oid !== null) {
            return [new WirelessSensor(WirelessSensorType::Rssi, $this->getDeviceId(), $oid, 'rutos-2xx', 1, 'RSRP', null, 1, 1)];
        }

        return [];
    }
}
