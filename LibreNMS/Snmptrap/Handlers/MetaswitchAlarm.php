<?php

/**
 * MetaswitchAlarm.php
 *
 * -Description-
 *
 * Handles METASWITCH-MIB::alarmTrap, sent by Metaswitch MetaView Server
 * (MVS) for every alarm raised or cleared on the Metaswitch network
 * elements it manages (call feature servers, signaling gateways, media
 * gateways, Perimeta SBCs and so on).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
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

class MetaswitchAlarm implements SnmptrapHandler
{
    /**
     * @param  Device  $device
     * @param  Trap  $trap
     * @return void
     */
    public function handle(Device $device, Trap $trap)
    {
        $name = $this->value($trap, 'alarmTrapDisplayName') ?: $this->value($trap, 'alarmTrapElementName') ?: 'unknown object';
        $group = $this->value($trap, 'alarmTrapGroupDisplay');
        $description = $this->firstLine($this->value($trap, 'alarmTrapDescription'));
        $severity = $this->value($trap, 'alarmTrapSeverity');
        $type = $this->alarmType($this->value($trap, 'alarmTrapAlarmType'));

        $message = sprintf(
            'Metaswitch alarm %s: %s%s | severity=%s (%s)%s',
            $type === 'clear' ? 'cleared' : 'raised',
            $name,
            $group ? " [$group]" : '',
            $severity === '' ? 'unknown' : $severity,
            $this->severityText($severity),
            $description ? " | $description" : ''
        );

        if ($type === 'attendToDependent') {
            $message .= ' | caused by a dependent object';
        }

        $trap->log($message, $this->eventSeverity($type, $severity));
    }

    private function value(Trap $trap, string $name): string
    {
        $oid = $trap->findOid("METASWITCH-MIB::$name");
        if (! $oid) {
            return '';
        }

        // MVS sends some Unsigned32 objects with another type, so net-snmp
        // prints them as "Wrong Type (should be Gauge32 or Unsigned32): 70".
        $value = preg_replace('/^Wrong Type \(should be [^)]*\):\s*/', '', $trap->getOidData($oid));

        return trim($value, "\" \t\n\r\0\x0B");
    }

    /**
     * alarmTrapDescription can span several lines. Keep only the first one;
     * the rest is detail that does not belong in a one-line event.
     */
    private function firstLine(string $text): string
    {
        return trim(strtok($text, "\r\n") ?: '');
    }

    private function alarmType(string $value): string
    {
        return match (true) {
            $value === '1', str_contains($value, 'clear') => 'clear',
            $value === '2', str_contains($value, 'attentionRequired') => 'attentionRequired',
            $value === '3', str_contains($value, 'attendToDependent') => 'attendToDependent',
            default => 'unknown',
        };
    }

    /**
     * Severity bands from the alarmTrapSeverity description in METASWITCH-MIB.
     */
    private function severityText(string $severity): string
    {
        if (! is_numeric($severity)) {
            return 'unknown';
        }

        $level = (int) $severity;

        return match (true) {
            $level >= 90 => 'fatal',
            $level >= 80 => 'error',
            $level >= 70 => 'unexpected',
            $level >= 60 => 'operational',
            $level >= 50 => 'audit',
            $level >= 40 => 'statistics',
            $level >= 30 => 'verbose operational',
            $level >= 20 => 'verbose statistics',
            default => 'diagnostics',
        };
    }

    private function eventSeverity(string $type, string $severity): Severity
    {
        if ($type === 'clear') {
            return Severity::Ok;
        }

        if (! is_numeric($severity)) {
            return Severity::Warning;
        }

        $level = (int) $severity;

        // A dependent alarm points at another object that has its own alarm.
        // Log it, but do not let it outrank the root cause.
        if ($type === 'attendToDependent') {
            return $level >= 60 ? Severity::Notice : Severity::Info;
        }

        return match (true) {
            $level >= 80 => Severity::Error,
            $level >= 70 => Severity::Warning,
            $level >= 60 => Severity::Notice,
            default => Severity::Info,
        };
    }
}
