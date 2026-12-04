<?php

/**
 * Clearpass.php
 *
 * Aruba ClearPass Policy Manager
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

use App\Models\Mempool;
use Illuminate\Support\Collection;
use LibreNMS\OS;

class Clearpass extends OS
{
    /**
     * System memory comes from CPPM-MIB (YAML), swap, buffers and cache from UCD-SNMP-MIB.
     * If CPPM-MIB returns no valid pool, fall back to the full UCD-SNMP-MIB set.
     *
     * @return Collection<int, Mempool>
     */
    public function discoverMempools()
    {
        $ucd = $this->discoverUcdMempools();
        $cppm = ($this->hasYamlDiscovery('mempools') ? $this->discoverYamlMempools() : new Collection)
            ->filter(fn (Mempool $mempool) => $mempool->isValid());

        if ($cppm->isEmpty()) {
            return $ucd;
        }

        return $cppm->concat(
            $ucd->filter(fn (Mempool $mempool) => in_array($mempool->mempool_class, ['swap', 'buffers', 'cached']))
        )->values();
    }
}
