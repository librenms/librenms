<?php

declare(strict_types=1);

/*
 * MempoolsPolling.php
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Interfaces\Polling;

use Illuminate\Database\Eloquent\Collection;

interface MempoolsPolling
{
    /**
     * Update the usage of mempools this source discovered.
     *
     * @param  Collection<int, \App\Models\Mempool>  $mempools
     * @return Collection<int, \App\Models\Mempool> the mempools that were polled
     */
    public function pollMempools(Collection $mempools): Collection;
}
