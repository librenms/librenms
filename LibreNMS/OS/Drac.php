<?php

/**
 * Drac.php
 *
 * Dell iDRAC and blade chassis CMC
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

use LibreNMS\OS;
use SnmpQuery;

class Drac extends OS
{
    // DELL-RAC-MIB::drsChassisStatusGroup, the status of a blade chassis, only a CMC has it
    private const string CHASSIS_STATUS_OID = '.1.3.6.1.4.1.674.10892.2.3.';

    /**
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     * @return array<string, array<int|string, mixed>|string>
     */
    protected function walkSensorYaml(array $yaml): array
    {
        // a rack iDRAC has no chassis status and it can take longer than the timeout to say so
        if ($this->isIdrac()) {
            foreach ($yaml as $class => $section) {
                $yaml[$class]['data'] = array_values(array_filter(
                    $section['data'] ?? [],
                    fn (array $item): bool => ! str_starts_with((string) ($item['num_oid'] ?? $item['value'] ?? ''), self::CHASSIS_STATUS_OID),
                ));
            }
        }

        return parent::walkSensorYaml($yaml);
    }

    private function isIdrac(): bool
    {
        // iDRAC, iDRAC7, iDRAC8...; a CMC is PowerEdge M1000e, VRTX or FX2
        return str_starts_with(SnmpQuery::cache()->get('DELL-RAC-MIB::drsProductShortName.0')->value(), 'iDRAC');
    }
}
