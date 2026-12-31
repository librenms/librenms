<?php

declare(strict_types=1);

/**
 * HpicfUsrAuthCLIAuthFailTest.php
 *
 * -Description-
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

namespace LibreNMS\Tests\Feature\SnmpTraps;

use App\Models\Device;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Enum\Severity;
use LibreNMS\Tests\Traits\RequiresDatabase;

final class HpicfUsrAuthCLIAuthFailTest extends SnmpTrapTestCase
{
    use RequiresDatabase;
    use DatabaseTransactions;

    /**
     * Test HpicfUsrAuthCLIAuthFail.php handler with a failed SSH login
     */
    public function testSshAuthFail(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-USER-AUTH::hpicfUsrAuthCLIAuthFail
DISMAN-EVENT-MIB::sysUpTimeInstance 148:4:10:06.89
HP-USER-AUTH::hpicfUsrAuthCLIFailCnt.0 2
HP-USER-AUTH::hpicfUsrAuthCLIInterface.0 ssh
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpicfUsrAuthMIB",
            'CLI authentication failed via ssh (fail count: 2)',
            'Could not handle HP-USER-AUTH::hpicfUsrAuthCLIAuthFail trap',
            [Severity::Warning, 'auth'],
            $device
        );
    }

    /**
     * Test HpicfUsrAuthCLIAuthFail.php handler with a failed telnet login
     */
    public function testTelnetAuthFail(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-USER-AUTH::hpicfUsrAuthCLIAuthFail
DISMAN-EVENT-MIB::sysUpTimeInstance 148:4:10:02.24
HP-USER-AUTH::hpicfUsrAuthCLIFailCnt.0 1
HP-USER-AUTH::hpicfUsrAuthCLIInterface.0 telnet
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpicfUsrAuthMIB",
            'CLI authentication failed via telnet (fail count: 1)',
            'Could not handle HP-USER-AUTH::hpicfUsrAuthCLIAuthFail trap',
            [Severity::Warning, 'auth'],
            $device
        );
    }
}
