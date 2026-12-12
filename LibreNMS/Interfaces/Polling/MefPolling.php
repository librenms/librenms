<?php

declare(strict_types=1);

/**
 * MefPolling.php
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Interfaces\Polling;

use App\Models\MefInfo;
use Illuminate\Support\Collection;

interface MefPolling
{
    /**
     * Poll the given MEF EVCs and update their attributes.
     * EVCs the device no longer reports are left unchanged.
     *
     * @param  Collection<int, MefInfo>  $mefs
     * @return Collection<int, MefInfo>
     */
    public function pollMef(Collection $mefs): Collection;
}
