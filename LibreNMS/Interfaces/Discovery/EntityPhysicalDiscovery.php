<?php

declare(strict_types=1);

/**
 * EntityPhysicalDiscovery.php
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
 * @copyright  2024 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Interfaces\Discovery;

use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface EntityPhysicalDiscovery
{
    /**
     * Discover the inventory of the device, entries that are not returned are removed.
     *
     * @return Collection<\App\Models\EntPhysical>
     *
     * @throws SnmpConnectionException when the device did not answer, the discovered inventory is kept
     */
    public function discoverEntityPhysical(): Collection;
}
