<?php

/**
 * HpicfPortSecAuthFailureTest.php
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
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Enum\Severity;
use LibreNMS\Tests\Traits\RequiresDatabase;

final class HpicfPortSecAuthFailureTest extends SnmpTrapTestCase
{
    use RequiresDatabase;
    use DatabaseTransactions;

    /**
     * Test HpicfPortSecAuthFailure.php handler with a matching port
     */
    public function testAuthFailureWithPort(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->make(['ifIndex' => 48, 'ifName' => '48']);
        $device->ports()->save($port);

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-USER-AUTH::hpicfPortSecAuthFailure
DISMAN-EVENT-MIB::sysUpTimeInstance 147:14:29:21.63
HP-USER-AUTH::hpicfUsrAuthWMAFailCnt.0 Wrong Type (should be Gauge32 or Unsigned32): 5279
HP-USER-AUTH::hpicfUsrAuthWMAFailVlan.0 1
HP-USER-AUTH::hpicfUsrAuthWMAFailPort.0 48
HP-USER-AUTH::hpicfUsrAuthWMAFailMAC.0 0:0:50:0:10:ab
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpicfUsrAuthMIB",
            'Port security authentication failure for MAC 0:0:50:0:10:ab on port 48 in VLAN 1',
            'Could not handle HP-USER-AUTH::hpicfPortSecAuthFailure trap',
            [Severity::Warning, 'interface', $port->port_id],
            $device
        );
    }

    /**
     * Test HpicfPortSecAuthFailure.php handler with a port that does not exist on the device
     */
    public function testPortNotFound(): void
    {
        $device = Device::factory()->create();

        \Log::shouldReceive('warning')->once()->with("SnmpTrap HpicfPortSecAuthFailure: Could not find port at ifIndex 99 for device: $device->hostname");

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-USER-AUTH::hpicfPortSecAuthFailure
DISMAN-EVENT-MIB::sysUpTimeInstance 147:14:29:21.60
HP-USER-AUTH::hpicfUsrAuthWMAFailCnt.0 Wrong Type (should be Gauge32 or Unsigned32): 5278
HP-USER-AUTH::hpicfUsrAuthWMAFailVlan.0 1
HP-USER-AUTH::hpicfUsrAuthWMAFailPort.0 99
HP-USER-AUTH::hpicfUsrAuthWMAFailMAC.0 0:be:0:1b:21:63
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpicfUsrAuthMIB",
            'Port security authentication failure for MAC 0:be:0:1b:21:63 on port 99 in VLAN 1',
            'Could not handle HP-USER-AUTH::hpicfPortSecAuthFailure trap',
            [Severity::Warning, 'trap', null],
            $device
        );
    }
}
