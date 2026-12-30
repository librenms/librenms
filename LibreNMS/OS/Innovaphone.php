<?php

/**
 * Innovaphone.php
 *
 * innovaphone PBX and VoIP gateways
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
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Innovaphone extends OS
{
    /**
     * Voice interface states, the names can have non-ASCII characters that yaml cannot decode
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('voice-interfaces', SensorType::State)]
    protected function discoverVoiceInterfaceSensors(): Collection
    {
        $sensors = new Collection;
        $states = SnmpQuery::walk('INNO-MIB::voiceIfState')->throwIfConnectionError()->pluck();
        $names = SnmpQuery::walk('INNO-MIB::voiceIfName')->pluck();

        foreach ($states as $index => $state) {
            $sensors->push(new Sensor([
                'sensor_class' => 'state',
                'sensor_oid' => ".1.3.6.1.4.1.6666.2.1.1.1.4.$index",
                'sensor_index' => $index,
                'sensor_type' => 'voiceIfState',
                'sensor_descr' => 'Interface ' . StringHelpers::decodeSnmpHexText($names[$index] ?? ''),
                'sensor_current' => $state,
                'entPhysicalIndex' => $index,
            ])->withStates([
                ['value' => 0, 'generic' => 2, 'descr' => 'down'],
                ['value' => 1, 'generic' => 0, 'descr' => 'up'],
            ]));
        }

        return $sensors;
    }
}
