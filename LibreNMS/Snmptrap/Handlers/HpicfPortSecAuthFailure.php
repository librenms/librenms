<?php

/**
 * HpicfPortSecAuthFailure.php
 *
 * -Description-
 *
 * HP ICF switches send the HP-USER-AUTH::hpicfPortSecAuthFailure trap when
 * a Port Security (network access) authentication request fails. The trap
 * carries the MAC address supplied in the failed request, the index of the
 * affected port and the associated VLAN.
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
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\Snmptrap\Handlers;

use App\Models\Device;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\SnmptrapHandler;
use LibreNMS\Snmptrap\Trap;
use Log;

class HpicfPortSecAuthFailure implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     *
     * @return void
     */
    public function handle(Device $device, Trap $trap)
    {
        $mac = $trap->getOidData($trap->findOid('HP-USER-AUTH::hpicfUsrAuthWMAFailMAC'));
        $port_index = $trap->getOidData($trap->findOid('HP-USER-AUTH::hpicfUsrAuthWMAFailPort'));
        $vlan = $trap->getOidData($trap->findOid('HP-USER-AUTH::hpicfUsrAuthWMAFailVlan'));

        $message = 'Port security authentication failure';
        if ($mac !== '') {
            $message .= " for MAC $mac";
        }

        $reference = null;
        $type = 'trap';
        $port_label = null;
        if ($port_index !== '') {
            $port = $device->ports()->where('ifIndex', $port_index)->first();
            if ($port) {
                $type = 'interface';
                $reference = $port->port_id;
                $port_label = $port->ifName;
            } else {
                Log::warning("SnmpTrap HpicfPortSecAuthFailure: Could not find port at ifIndex {$port_index} for device: " . $device->hostname);
                $port_label = $port_index;
            }
        }
        if ($port_label !== null) {
            $message .= " on port $port_label";
        }
        if ($vlan !== '') {
            $message .= " in VLAN $vlan";
        }

        $trap->log($message, Severity::Warning, $type, $reference);
    }
}
