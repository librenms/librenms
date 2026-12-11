<?php

declare(strict_types=1);

/**
 * Swos.php
 *
 * Mikrotik SwitchOS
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

use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\OS\Traits\MikrotikPowerEthernet;
use LibreNMS\OS\Traits\MikrotikTransceiver;

class Swos extends OS implements TransceiverDiscovery, PoeDiscovery, PoePolling
{
    use MikrotikPowerEthernet;
    use MikrotikTransceiver;
}
