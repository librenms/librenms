<?php

/**
 * Asa.php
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
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use Illuminate\Support\Collection;
use SnmpQuery;

class Asa extends Shared\Cisco
{
    /**
     * ENTITY-SENSOR-MIB values of ASA security contexts are not valid, CISCO-ENTITY-SENSOR-MIB values are
     */
    public function discoverEntitySensors(): Collection
    {
        return str_ends_with((string) $this->getDevice()->hardware, 'sc') ? $this->discoverCiscoEntitySensors() : parent::discoverEntitySensors();
    }

    // disable unsupported netstats
    public function pollIcmpNetstats(array $oids): array
    {
        return [];
    }

    public function pollIpNetstats(array $oids): array
    {
        return [];
    }

    public function pollUdpNetstats(array $oids): array
    {
        return [];
    }

    public function pollTcpNetstats(array $oids): array
    {
        return [];
    }

    public function discoverPorts(): array
    {
        return SnmpQuery::enumStrings()->walk(['IF-MIB::ifTable', 'IF-MIB::ifXTable'])->throwIfFailed()
            ->mapTable(function (array $row, string $index, string ...$extraIndexes): ?array {
                if ($extraIndexes !== [] || ! ctype_digit($index)) {
                    return null;
                }

                $port = [];
                foreach ($row as $oid => $value) {
                    $port[substr($oid, strlen('IF-MIB::'))] = $value;
                }

                return ['ifIndex' => (int) $index] + $port;
            })->filter()->values()->all();
    }
}
