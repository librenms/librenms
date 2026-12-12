<?php

/**
 * PoePortOnOff.php
 *
 * -Description-
 *
 * Switches send the POWER-ETHERNET-MIB::pethPsePortOnOffNotification trap
 * whenever the PoE state of a port changes, for example when a powered
 * device starts or stops receiving power. The state is carried in the
 * POWER-ETHERNET-MIB::pethPsePortDetectionStatus variable, whose instance
 * is the group and port index of the affected PSE port. The port is
 * resolved through the device's PoE mapping, with the port index serving
 * as the ifIndex as a fallback for devices without such a mapping.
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
use Illuminate\Support\Str;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\SnmptrapHandler;
use LibreNMS\Snmptrap\Trap;
use Log;

class PoePortOnOff implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     *
     * @return void
     */
    public function handle(Device $device, Trap $trap)
    {
        $oid = $trap->findOid('POWER-ETHERNET-MIB::pethPsePortDetectionStatus');

        if ($oid === '') {
            Log::warning('SnmpTrap PoePortOnOff: Trap without pethPsePortDetectionStatus for device: ' . $device->hostname);

            return;
        }

        $status = $trap->getOidData($oid);

        $severity = match ($status) {
            'fault', 'otherFault' => Severity::Warning,
            'disabled' => Severity::Notice,
            default => Severity::Info,
        };

        $label = match ($status) {
            'deliveringPower' => 'delivering power',
            'otherFault' => 'other fault',
            default => $status,
        };

        $reference = null;
        $type = 'trap';
        $port_label = null;
        if (preg_match('/pethPsePortDetectionStatus\.([\d.]+)$/', $oid, $matches)) {
            $instance = $matches[1];
            $port = $device->portsPoe()->where('poe_index', $instance)->first()?->port;
            if (! $port) {
                $port = $device->ports()->where('ifIndex', Str::afterLast($instance, '.'))->first();
            }
            if ($port) {
                $type = 'interface';
                $reference = $port->port_id;
                $port_label = $port->ifName;
            } else {
                Log::warning("SnmpTrap PoePortOnOff: Could not find port for PoE instance {$instance} for device: " . $device->hostname);
                $port_label = $instance;
            }
        }

        $trap->log('PoE port ' . ($port_label ?? 'unknown') . ': ' . $label, $severity, $type, $reference);
    }
}
