<?php

/**
 * LenovoXccAlert.php
 *
 * -Description-
 *
 * Lenovo ThinkSystem servers forward XCC (XClarity Controller) alert events
 * as SNMP traps from the LENOVO-XCC-ALERT-MIB. The event text is carried in
 * the altMsgText variable, together with the Lenovo common event ID
 * (altCommonEventID) and a severity value (altPriority).
 *
 * Documented altPriority values are 0 (Critical), 2 (Non-Critical),
 * 4 (System Alert) and 8 (Recovery); other values are treated as
 * informational.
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

class LenovoXccAlert implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     *
     * @return void
     */
    public function handle(Device $device, Trap $trap): void
    {
        $message = $trap->getOidData($trap->findOid('LENOVO-XCC-ALERT-MIB::altMsgText'));

        if ($message === '') {
            Log::warning('SnmpTrap LenovoXccAlert: Trap without altMsgText for device: ' . $device->hostname);

            return;
        }

        $event_id = $trap->getOidData($trap->findOid('LENOVO-XCC-ALERT-MIB::altCommonEventID'));
        if ($event_id !== '') {
            $message .= " ($event_id)";
        }

        $priority = preg_replace('/\D/', '', $trap->getOidData($trap->findOid('LENOVO-XCC-ALERT-MIB::altPriority'))) ?? '';

        $severity = match ($priority) {
            '0' => Severity::Error,
            '2' => Severity::Warning,
            '8' => Severity::Ok,
            default => Severity::Info,
        };

        $trap->log($message, $severity);
    }
}
