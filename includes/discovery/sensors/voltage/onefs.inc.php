<?php

declare(strict_types=1);

/**
 * onefs.inc.php
 *
 * LibreNMS power module for OneFS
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
 * @copyright  2017 Neil Lathwood
 * @author     Neil Lathwood <gh+n@laf.io>
 */

use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\SensorType;

Log::info('OneFS: ', ['nlb' => true]);
$oids = snmpwalk_cache_multi_oid($device, 'powerSensorTable', [], 'ISILON-MIB');

foreach ($oids as $index => $entry) {
    if (is_numeric($entry['powerSensorValue']) && is_numeric($index)) {
        $descr = $entry['powerSensorDescription'];
        $oid = '.1.3.6.1.4.1.12124.2.55.1.4.' . $index;
        $current = $entry['powerSensorValue'];
        discover_sensor(null, SensorType::Voltage, $device, $oid, $index, 'onefs', $descr, '1', '1', null, null, null, null, $current);
    }
}

unset($oids);
