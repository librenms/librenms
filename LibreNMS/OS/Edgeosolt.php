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

    protected function discoverPortRows(): array
    {
        return $this->sfpPortRows(['ubntSfpUp', 'ubntSfpName']);
    }

    protected function pollPortRows(array $knownPorts, bool $selected): array
    {
        $columns = ['ubntSfpUp', 'ubntSfpRxBytes', 'ubntSfpTxBytes'];
        if ($this->portAssociationMode() !== 'ifIndex') {
            $columns[] = 'ubntSfpName';
        }

        return $this->sfpPortRows($columns);
    }

    private function sfpPortRows(array $columns): array
    {
        $ports = [];
        foreach ($this->portTable(array_map(fn ($column) => "UBNT-UFIBER-MIB::$column", $columns)) as $index => $row) {
            $ports[1000 + $index] = $this->mapPortFields($row, [
                'ifName' => 'ubntSfpName',
                'ifDescr' => 'ubntSfpName',
                'ifInOctets' => 'ubntSfpRxBytes',
                'ifOutOctets' => 'ubntSfpTxBytes',
            ]) + ['ifAdminStatus' => 'up', 'ifOperStatus' => ($row['ubntSfpUp'] ?? 0) == 1 ? 'up' : 'down'];
        }

        return $ports;
    }
}
