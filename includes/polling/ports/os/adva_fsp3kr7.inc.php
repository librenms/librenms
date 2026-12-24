<?php

declare(strict_types=1);

/**
 * adva_fsp3kr7.inc.php
 *
 * LibreNMS ADVA FSP 3000 R7 port poller include
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Michael Hobl
 * @author     Michael Hobl <michael@hobl.com.au>
 */

/** @var LibreNMS\OS\AdvaFsp3kr7 $os */
foreach ($os->facilitySpeeds() as $adva_ifindex => $adva_speed) {
    if (isset($port_stats[$adva_ifindex]) && empty($port_stats[$adva_ifindex]['ifHighSpeed'])) {
        $port_stats[$adva_ifindex]['ifHighSpeed'] = $adva_speed;
    }
}
unset($adva_ifindex, $adva_speed);
