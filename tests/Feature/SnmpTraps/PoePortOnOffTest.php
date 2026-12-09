<?php

/**
 * PoePortOnOffTest.php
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

final class PoePortOnOffTest extends SnmpTrapTestCase
{
    use RequiresDatabase;
    use DatabaseTransactions;

    /**
     * Test PoePortOnOff.php handler with a fault status and a matching port
     */
    public function testFaultWithPort(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->make(['ifIndex' => 19, 'ifName' => '19']);
        $device->ports()->save($port);

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 POWER-ETHERNET-MIB::pethPsePortOnOffNotification
DISMAN-EVENT-MIB::sysUpTimeInstance 415:6:16:48.66
POWER-ETHERNET-MIB::pethPsePortDetectionStatus.1.19 fault
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 POWER-ETHERNET-MIB::powerEthernetMIB",
            'PoE port 19: fault',
            'Could not handle POWER-ETHERNET-MIB::pethPsePortOnOffNotification trap',
            [Severity::Warning, 'interface', $port->port_id],
            $device
        );
    }

    /**
     * Test PoePortOnOff.php handler with a delivering power status and a matching port
     */
    public function testDeliveringPowerWithPort(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->make(['ifIndex' => 4, 'ifName' => '4']);
        $device->ports()->save($port);

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 POWER-ETHERNET-MIB::pethPsePortOnOffNotification
DISMAN-EVENT-MIB::sysUpTimeInstance 427:7:17:01.63
POWER-ETHERNET-MIB::pethPsePortDetectionStatus.1.4 deliveringPower
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 POWER-ETHERNET-MIB::powerEthernetMIB",
            'PoE port 4: delivering power',
            'Could not handle POWER-ETHERNET-MIB::pethPsePortOnOffNotification trap',
            [Severity::Info, 'interface', $port->port_id],
            $device
        );
    }

    /**
     * Test PoePortOnOff.php handler with a port that does not exist on the device
     */
    public function testPortNotFound(): void
    {
        $device = Device::factory()->create();

        \Log::shouldReceive('warning')->once()->with("SnmpTrap PoePortOnOff: Could not find port at ifIndex 42 for device: $device->hostname");

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.168.5.5]:162
SNMPv2-MIB::snmpTrapOID.0 POWER-ETHERNET-MIB::pethPsePortOnOffNotification
DISMAN-EVENT-MIB::sysUpTimeInstance 415:6:52:38.06
POWER-ETHERNET-MIB::pethPsePortDetectionStatus.1.42 deliveringPower
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 POWER-ETHERNET-MIB::powerEthernetMIB",
            'PoE port 42: delivering power',
            'Could not handle POWER-ETHERNET-MIB::pethPsePortOnOffNotification trap',
            [Severity::Info, 'trap', null],
            $device
        );
    }
}
