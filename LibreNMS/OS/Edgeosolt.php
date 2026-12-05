<?php

/**
 * Edgeos.php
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
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\Ports\PortRows;
use SnmpQuery;

class Edgeosolt extends \LibreNMS\OS
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        $hw = snmpwalk_cache_oid($this->getDeviceArray(), 'hrSWRunParameters', [], 'HOST-RESOURCES-MIB');
        foreach ($hw as $entry) {
            if (preg_match('/(?<=UBNT )(.*)(?= running on)/', (string) $entry['hrSWRunParameters'], $matches)) {
                $this->getDevice()->hardware = $matches[0];
                break;
            }
        }
    }

    public function discoverPorts(): array
    {
        return $this->sfpPortRows(['UBNT-UFIBER-MIB::ubntSfpUp', 'UBNT-UFIBER-MIB::ubntSfpName']);
    }

    public function pollPorts(array $knownPorts, bool $selected): array
    {
        if ($knownPorts === []) {
            return [];
        }

        return PortRows::forKnownPorts($this->sfpPortRows(['UBNT-UFIBER-MIB::ubntSfpUp', 'UBNT-UFIBER-MIB::ubntSfpRxBytes', 'UBNT-UFIBER-MIB::ubntSfpTxBytes', 'UBNT-UFIBER-MIB::ubntSfpName']), $knownPorts);
    }

    private function sfpPortRows(array $columns): array
    {
        return SnmpQuery::walk($columns)->throwIfFailed()
            ->mapTable(fn (array $row, int $index) => [
                'ifIndex' => 1000 + $index,
            ] + PortRows::mapFields($row, [
                'ifName' => 'UBNT-UFIBER-MIB::ubntSfpName',
                'ifDescr' => 'UBNT-UFIBER-MIB::ubntSfpName',
                'ifInOctets' => 'UBNT-UFIBER-MIB::ubntSfpRxBytes',
                'ifOutOctets' => 'UBNT-UFIBER-MIB::ubntSfpTxBytes',
            ]) + ['ifAdminStatus' => 'up', 'ifOperStatus' => ($row['UBNT-UFIBER-MIB::ubntSfpUp'] ?? 0) == 1 ? 'up' : 'down'])
            ->all();
    }
}
