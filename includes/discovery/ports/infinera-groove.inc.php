<?php

/**
 * infinera-groove.inc.php
 *
 * LibreNMS ports discovery for Infinera Groove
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
 * @copyright  2026 Nick Hilliard
 * @author     Nick Hilliard <nick@foobar.org>
 */

use LibreNMS\OS\InfineraGroove;

// Groove has no IF-MIB, so walking through IF-MIB returns nothing useful.
// Discover the client ports from the per-speed tables, with the same
// ifIndex the poller uses.
if ($os instanceof InfineraGroove) {
    foreach ($os->getClientPorts(withStatistics: false) as $ifIndex => $port) {
        $port_stats[$ifIndex] = array_merge($port_stats[$ifIndex] ?? [], $port);
    }
}
