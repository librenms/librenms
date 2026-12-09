<?php

/**
 * HpIcfEventDescription.php
 *
 * -Description-
 *
 * HP ICF switches (e.g. the HP E3800 series) forward syslog events as
 * SNMP traps. The event text is carried in the RMON-MIB::eventDescription
 * variable and is prefixed with a severity character (E, W or I),
 * followed by date, time and a sequence number.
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

class HpIcfEventDescription implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     *
     * @param  Device  $device
     * @param  Trap  $trap
     * @return void
     */
    public function handle(Device $device, Trap $trap)
    {
        $event = $trap->getOidData($trap->findOid('RMON-MIB::eventDescription'));

        if ($event === '') {
            Log::warning('SnmpTrap HpIcfEventDescription: Trap without eventDescription for device: ' . $device->hostname);

            return;
        }

        $severity = match ($event[0]) {
            'E' => Severity::Error,
            'W' => Severity::Warning,
            default => Severity::Info,
        };

        // strip the "<severity> <MM/DD/YY> <HH:MM:SS> <sequence> " prefix
        $message = preg_replace('/^\S \d{2}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2} \d+ /', '', $event) ?? $event;

        $reference = null;
        $type = 'trap';
        if (preg_match('/port (\d+)/i', $event, $matches)) {
            $port = $device->ports()->where('ifName', $matches[1])->first();
            if ($port) {
                $type = 'interface';
                $reference = $port->port_id;
            } else {
                Log::warning("SnmpTrap HpIcfEventDescription: Could not find port at ifName {$matches[1]} for device: " . $device->hostname);
            }
        }

        $trap->log($message, $severity, $type, $reference);
    }
}
