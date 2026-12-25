<?php

/**
 * XpandIp.php
 *
 * Nera Evolution Series XPAND IP microwave radios (enterprise 2378)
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
 *
 * @copyright  2026 Maikel de Boer
 * @author     Maikel de Boer <mdb@tampnet.com>
 */

declare(strict_types=1);

namespace LibreNMS\OS;

use Illuminate\Support\Str;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessPowerDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class XpandIp extends OS implements WirelessPowerDiscovery, WirelessSnrDiscovery
{
    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessPower(): array
    {
        return $this->discoverMeasurements(WirelessSensorType::Power, [
            'RF INPUT LEVEL' => 'RX Main',
            'RF INPUT LEVEL SPACE' => 'RX Diversity',
            'RF OUTPUT LEVEL' => 'TX',
        ]);
    }

    /**
     * @return array<int, WirelessSensor>
     */
    public function discoverWirelessSnr(): array
    {
        return $this->discoverMeasurements(WirelessSensorType::Snr, ['SNR' => 'SNR']);
    }

    /**
     * No MIB is available for this table, the columns are: 2 entity path, 3 measurement name, 5 value
     *
     * @param  array<string, string>  $labels  measurement name => sensor description
     * @return array<int, WirelessSensor>
     */
    private function discoverMeasurements(WirelessSensorType $type, array $labels): array
    {
        $table = SnmpQuery::cache()->numeric()->walk('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1')->throwIfConnectionError();
        $entities = $table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.2');
        $values = $table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.5');

        $sensors = [];
        foreach ($table->pluck('.1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.3') as $index => $name) {
            if (! isset($labels[$name], $entities[$index], $values[$index])) {
                continue;
            }

            $slot = Str::between($entities[$index], '/ne/', '/'); // /ne/frame-1/slot-4/xcvr => frame-1/slot-4

            $sensors[] = new WirelessSensor(
                $type,
                $this->getDeviceId(),
                ".1.3.6.1.4.1.2378.1.1.2.2.2.2.1.1.5.$index",
                'xpand-ip',
                $index,
                "$slot $labels[$name]",
                $values[$index],
            );
        }

        return $sensors;
    }
}
