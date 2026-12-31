<?php

/**
 * Sub10.php
 *
 * Sub10 Systems wireless bridges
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Util\Number;
use SnmpQuery;

class Sub10 extends OS
{
    /**
     * The limits are in the rows of the temperature alarms, YAML cannot look up a row by its name.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('modem-temperature', SensorType::Temperature)]
    protected function discoverModemTemperature(): Collection
    {
        $temperature = SnmpQuery::get('SUB10SYSTEMS-MIB::sub10UnitLclMWUTemperature.0')->throwIfConnectionError()->value();
        if (! is_numeric($temperature)) {
            return new Collection;
        }

        // the first match is the fixed alarm, users can add alarms with the same name after it
        $alarms = new Collection(SnmpQuery::walk([
            'SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmName',
            'SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmRaiseThresh',
        ])->valuesByIndex());

        return new Collection([
            new Sensor([
                'sensor_class' => SensorType::Temperature->value,
                'sensor_oid' => '.1.3.6.1.4.1.39003.3.1.1.13.0',
                'sensor_index' => '.1.3.6.1.4.1.39003.3.1.1.13.0',
                'sensor_type' => 'sub10',
                'sensor_descr' => 'Modem',
                'sensor_current' => Number::cast($temperature),
                'sensor_limit_low' => $alarms->firstWhere('SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmName', 'MWU Temperature Low')['SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmRaiseThresh'] ?? null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => $alarms->firstWhere('SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmName', 'MWU Temperature High')['SUB10SYSTEMS-MIB::sub10UnitMgmtAlarmRaiseThresh'] ?? null,
            ]),
        ]);
    }
}
