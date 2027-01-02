<?php

declare(strict_types=1);

/**
 * HpicfUsrAuthCLIAuthFail.php
 *
 * -Description-
 *
 * HP ICF switches send the HP-USER-AUTH::hpicfUsrAuthCLIAuthFail trap when
 * CLI password authentication fails, for example on a failed SSH login.
 * The trap carries the authentication interface (serial, telnet, ssh,
 * sshPublicKey, webui, ...) and a count of failed authentication
 * notifications.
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

class HpicfUsrAuthCLIAuthFail implements SnmptrapHandler
{
    /**
     * Handle snmptrap.
     * Data is pre-parsed and delivered as a Trap.
     */
    public function handle(Device $device, Trap $trap): void
    {
        $interface = $trap->getOidData($trap->findOid('HP-USER-AUTH::hpicfUsrAuthCLIInterface'));
        $fail_cnt = $trap->getOidData($trap->findOid('HP-USER-AUTH::hpicfUsrAuthCLIFailCnt'));

        $message = 'CLI authentication failed';
        if ($interface !== '') {
            $message .= " via $interface";
        }
        if ($fail_cnt !== '') {
            $message .= " (fail count: $fail_cnt)";
        }

        $trap->log($message, Severity::Warning, 'auth');
    }
}
