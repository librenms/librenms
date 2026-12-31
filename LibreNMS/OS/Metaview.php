<?php

/**
 * Metaview.php
 *
 * MetaView Server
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

use Illuminate\Support\Str;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\OS;
use SnmpQuery;

class Metaview extends OS
{
    /**
     * Reads the first row of METASWITCH-MIB::cFSStatsR4Table: the current 5 minutes of the first call feature server.
     * Uses the num_oid of the yaml, because net-snmp needs most of a minute to load METASWITCH-MIB.
     */
    protected function walkSensorYaml(array $yaml): YamlSnmpData
    {
        $data = new YamlSnmpData;
        $values = SnmpQuery::numeric()->next(str_replace('.{{ $index }}', '', array_column($yaml['count']['data'], 'num_oid')))->throwIfConnectionError()->values();

        foreach ($yaml['count']['data'] as $item) {
            $column = Str::before($item['num_oid'], '{{ $index }}');

            // the next oid of a column without rows is in another column or outside of the table
            foreach ($values as $oid => $value) {
                if (str_starts_with($oid, $column)) {
                    $data->addTableRow($item['oid'], Str::after($oid, $column), [$item['oid'] => $value]);
                }
            }
        }

        return $data;
    }
}
