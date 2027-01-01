<?php

/**
 * AdvaFsp3kr7.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Michael Hobl
 * @author     Michael Hobl <michael@hobl.com.au>
 */

declare(strict_types=1);

namespace LibreNMS\OS;

use LibreNMS\OS;
use SnmpQuery;

class AdvaFsp3kr7 extends OS
{
    protected function modifyPortData(array $rows): array
    {
        foreach ($this->facilitySpeeds() as $ifIndex => $speed) {
            if (isset($rows[$ifIndex]) && empty($rows[$ifIndex]['ifHighSpeed'])) {
                $rows[$ifIndex]['ifHighSpeed'] = $speed;
            }
        }

        return $rows;
    }

    /**
     * IF-MIB has no speeds, but the facility type of an Ethernet client port gives its rate.
     *
     * @return array<int, int> Speed in Mbps, keyed by ifIndex
     */
    public function facilitySpeeds(): array
    {
        $facilities = SnmpQuery::enumStrings()->walk([
            'ADVA-FSPR7-MIB::entityFacilityType',
            'ADVA-FSPR7-MIB::entityFacilityOneIndex',
        ])->throwIfConnectionError()->valuesByIndex();

        $speeds = [];
        foreach ($facilities as $facility) {
            $speed = match ($facility['ADVA-FSPR7-MIB::entityFacilityType'] ?? null) {
                'ifType1GbE', 'ifType1000BaseT' => 1000,
                'ifType10GbE', 'ifType10GbELan' => 10000,
                'ifType25GbE' => 25000,
                'ifType40GbE' => 40000,
                'ifType100GbE' => 100000,
                default => null,
            };
            if ($speed !== null && isset($facility['ADVA-FSPR7-MIB::entityFacilityOneIndex'])) {
                $speeds[(int) $facility['ADVA-FSPR7-MIB::entityFacilityOneIndex']] = $speed;
            }
        }

        return $speeds;
    }
}
