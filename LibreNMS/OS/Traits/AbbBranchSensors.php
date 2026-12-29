<?php

/**
 * AbbBranchSensors.php
 *
 * Branch currents of the ABB circuit measurement systems
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

declare(strict_types=1);

namespace LibreNMS\OS\Traits;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use SnmpQuery;

trait AbbBranchSensors
{
    /**
     * In PHP because the MIBs have no table, every branch is its own object: TRMSsens1, TRMSsens2, ...
     *
     * @return Collection<int, Sensor>
     */
    private function branchCurrentSensors(string $currentOid, string $nameOid, string $phaseOid): Collection
    {
        $sensors = new Collection;
        $names = SnmpQuery::walk($nameOid)->throwIfConnectionError()->values();
        $currents = SnmpQuery::walk($currentOid)->throwIfConnectionError()->values();
        $phases = SnmpQuery::walk($phaseOid)->values();

        foreach ($names as $oid => $name) {
            $branch = Str::after($oid, $nameOid);
            $name = trim($name);
            $phase = $phases["$phaseOid$branch"] ?? 0;
            $current = $currents["$currentOid$branch"] ?? null;

            // branches without a name are not configured, 32767 means no sensor is connected
            if ($name === '' || ! is_numeric($current) || $current == 32767) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => 'current',
                'sensor_oid' => ".1.3.6.1.4.1.51055.1.1.$branch",
                'sensor_index' => $branch,
                'sensor_type' => $this->getName(),
                'sensor_descr' => $phase ? "$name (L$phase)" : $name,
                'sensor_divisor' => 100,
                'sensor_current' => $current / 100,
            ]));
        }

        return $sensors;
    }
}
