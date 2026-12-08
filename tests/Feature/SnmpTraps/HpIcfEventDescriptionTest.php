<?php

/**
 * HpIcfEventDescriptionTest.php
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

final class HpIcfEventDescriptionTest extends SnmpTrapTestCase
{
    use RequiresDatabase;
    use DatabaseTransactions;

    /**
     * Test HpIcfEventDescription.php handler with a warning event and a matching port
     *
     * @return void
     */
    public function testExcessiveLinkStateTransitions(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->make(['ifName' => '5', 'ifDescr' => 'Eth1/0/5']);
        $device->ports()->save($port);

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-ICF-OID::hpSwitchJ9576.0.2
DISMAN-EVENT-MIB::sysUpTimeInstance 147:5:58:56.14
RMON-MIB::eventDescription.2672 W 03/19/24 12:31:37 02672 FFI: port 5-Excessive link state transitions
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpSwitchJ9576",
            'FFI: port 5-Excessive link state transitions',
            'Could not handle HP-ICF-OID::hpSwitchJ9576.0.2 trap',
            [Severity::Warning, 'interface', $port->port_id],
            $device
        );
    }

    /**
     * Test HpIcfEventDescription.php handler with an info event without a port
     *
     * @return void
     */
    public function testManagerLogin(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-ICF-OID::hpSwitchJ9576.0.2
DISMAN-EVENT-MIB::sysUpTimeInstance 147:1:16:03.11
RMON-MIB::eventDescription.179 I 03/19/24 07:48:44 00179 mgr: SME SSH from 192.0.2.86 - MANAGER Mode
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpSwitchJ9576",
            'mgr: SME SSH from 192.0.2.86 - MANAGER Mode',
            'Could not handle HP-ICF-OID::hpSwitchJ9576.0.2 trap',
            [Severity::Info, 'trap', null],
            $device
        );
    }

    /**
     * Test HpIcfEventDescription.php handler with a port that does not exist on the device
     *
     * @return void
     */
    public function testPortNotFound(): void
    {
        $device = Device::factory()->create();

        \Log::shouldReceive('warning')->once()->with("SnmpTrap HpIcfEventDescription: Could not find port at ifName 48 for device: $device->hostname");

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 HP-ICF-OID::hpSwitchJ9576.0.2
DISMAN-EVENT-MIB::sysUpTimeInstance 147:9:36:02.18
RMON-MIB::eventDescription.435 I 03/19/24 16:08:43 00435 ports: port 48 is Blocked by AAA
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 HP-ICF-OID::hpSwitchJ9576",
            'ports: port 48 is Blocked by AAA',
            'Could not handle HP-ICF-OID::hpSwitchJ9576.0.2 trap',
            [Severity::Info, 'trap', null],
            $device
        );
    }
}
