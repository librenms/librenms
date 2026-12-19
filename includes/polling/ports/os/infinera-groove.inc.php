<?php

/**
 * infinera-groove.inc.php
 *
 * LibreNMS ports poller module for Infinera Groove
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
 * @copyright  2019 Nick Hilliard
 * @author     Nick Hilliard <nick@foobar.org>
 */

use LibreNMS\OS\InfineraGroove;

// Groove has no IF-MIB: the client ports come from the per-speed tables,
// see LibreNMS\OS\InfineraGroove::getClientPorts()
if ($os instanceof InfineraGroove) {
    foreach ($os->getClientPorts(withStatistics: true) as $ifIndex => $port) {
        $port_stats[$ifIndex] = array_merge($port_stats[$ifIndex] ?? [], $port);
    }
}
