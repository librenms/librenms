<?php

declare(strict_types=1);

/**
 * AviatIetfAlarm.php
 *
 * Aviat WTM 4000 (AOS 6.x) alarm state-change trap.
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

namespace LibreNMS\Snmptrap\Handlers;

use App\Models\Device;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\SnmptrapHandler;
use LibreNMS\Snmptrap\Trap;

class AviatIetfAlarm implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     */
    public function handle(Device $device, Trap $trap): void
    {
        $severity = $trap->getOidData($trap->findOid('AVIAT-IETF-ALARMS-MIB::aviatIetfAlarmPerceivedSeverity'));
        $resource = $trap->getOidData($trap->findOid('AVIAT-IETF-ALARMS-MIB::aviatIetfAlarmResource'));
        $text = $trap->getOidData($trap->findOid('AVIAT-IETF-ALARMS-MIB::aviatIetfAlarmText'));
        $cause = $trap->getOidData($trap->findOid('AVIAT-IETF-ALARMS-MIB::aviatIetfAlarmProbableCauseString'));

        // ItuPerceivedSeverity integer order is inverted relative to severity (critical=3 < warning=6)
        $logSeverity = match ($severity) {
            'critical', '3' => Severity::Error,
            'major', '4' => Severity::Warning,
            'minor', '5' => Severity::Notice,
            'warning', '6' => Severity::Notice,
            'cleared', '1' => Severity::Ok,
            default => Severity::Info,
        };

        $message = 'Aviat alarm';
        if ($resource) {
            $message .= " on $resource";
        }
        if ($text) {
            $message .= ": $text";
        }
        if ($severity) {
            $message .= " (severity: $severity)";
        }
        if ($cause && $cause !== $text) {
            $message .= " [cause: $cause]";
        }

        $trap->log($message, $logSeverity);
    }
}
