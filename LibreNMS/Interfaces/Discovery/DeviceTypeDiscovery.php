<?php

declare(strict_types=1);

/**
 * DeviceTypeDiscovery.php
 *
 * Decides the device type where one OS covers devices of different types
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
 * @copyright  2026 LibreNMS contributors
 * @author     Andrei-Alexandru Bleortu
 */

namespace LibreNMS\Interfaces\Discovery;

interface DeviceTypeDiscovery
{
    /**
     * The type of this device, or null for the OS default.
     * Core discovery asks on every run, so a partial discovery keeps it too.
     */
    public function discoverDeviceType(): ?string;
}
