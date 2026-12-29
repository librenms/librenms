<?php

declare(strict_types=1);

/**
 * AbbInsite.php
 *
 * ABB InSite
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

namespace LibreNMS\OS;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\OS\Traits\AbbBranchSensors;

class AbbInsite extends OS
{
    use AbbBranchSensors;

    /**
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('branches', SensorType::Current)]
    protected function discoverBranchCurrent(): Collection
    {
        return $this->branchCurrentSensors('INSITE::tRMSsens', 'INSITE::branchNamesens', 'INSITE::phasesens');
    }
}
