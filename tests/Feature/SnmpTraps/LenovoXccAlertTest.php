<?php

declare(strict_types=1);

/**
 * LenovoXccAlertTest.php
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

final class LenovoXccAlertTest extends SnmpTrapTestCase
{
    use RequiresDatabase;
    use DatabaseTransactions;

    /**
     * Test LenovoXccAlert.php with an application alert (System Alert priority)
     */
    public function testApplicationAlert(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:33:44.44
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:19:25 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Other
LENOVO-XCC-ALERT-MIB::altPriority 4
LENOVO-XCC-ALERT-MIB::altMsgText Flash UEFI of SN# ABC123XYZ from (192.0.2.86) succeeded for user admin .
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPUP4010I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
            'Flash UEFI of SN# ABC123XYZ from (192.0.2.86) succeeded for user admin . (FQXSPUP4010I)',
            'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS trap',
            [Severity::Info],
            $device
        );
    }

    /**
     * Test LenovoXccAlert.php with a remote login alert
     */
    public function testRemoteLoginAlert(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapRLogin
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:21:35.47
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:07:17 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Remote Login
LENOVO-XCC-ALERT-MIB::altPriority 4
LENOVO-XCC-ALERT-MIB::altMsgText Security: Userid: admin had 1 login failures from IPMI client at IP address 192.0.2.86.
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPSE4028I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
            'Security: Userid: admin had 1 login failures from IPMI client at IP address 192.0.2.86. (FQXSPSE4028I)',
            'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapRLogin trap',
            [Severity::Info],
            $device
        );
    }

    /**
     * Test LenovoXccAlert.php with a network change alert using a priority not documented in the MIB
     */
    public function testNetworkChangeAlert(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapNwChangeS
DISMAN-EVENT-MIB::sysUpTimeInstance 0:0:03:35.49
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:00:17 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - BMC Network event
LENOVO-XCC-ALERT-MIB::altPriority 15
LENOVO-XCC-ALERT-MIB::altMsgText LAN: Ethernet[IMM : ep2] interface is no longer active.
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPNM4013I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
            'LAN: Ethernet[IMM : ep2] interface is no longer active. (FQXSPNM4013I)',
            'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapNwChangeS trap',
            [Severity::Info],
            $device
        );
    }

    /**
     * Test LenovoXccAlert.php with a trap without altCommonEventID
     */
    public function testMissingEventId(): void
    {
        $device = Device::factory()->create();

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:33:44.44
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:19:25 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Other
LENOVO-XCC-ALERT-MIB::altPriority 4
LENOVO-XCC-ALERT-MIB::altMsgText Sensor SMM Mode has asserted.
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
            'Sensor SMM Mode has asserted.',
            'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS trap',
            [Severity::Info],
            $device
        );
    }

    /**
     * Test LenovoXccAlert.php with a trap without altMsgText
     */
    public function testMissingMsgText(): void
    {
        $device = Device::factory()->create();
        \Log::shouldReceive('warning')->once()->with("SnmpTrap LenovoXccAlert: Trap without altMsgText for device: $device->hostname");

        $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:33:44.44
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:19:25 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Other
LENOVO-XCC-ALERT-MIB::altPriority 4
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPUN0009I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
            [], // no log entries should be sent
            'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS trap',
            device: $device,
        );
    }

    /**
     * Test LenovoXccAlert.php severity mapping for the priorities documented in the MIB
     */
    public function testPrioritySeverityMapping(): void
    {
        $device = Device::factory()->create();

        foreach ([['0', Severity::Error], ['2', Severity::Warning], ['8', Severity::Ok]] as [$priority, $severity]) {
            $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:33:44.44
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:19:25 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Other
LENOVO-XCC-ALERT-MIB::altPriority $priority
LENOVO-XCC-ALERT-MIB::altMsgText Sensor SMM Mode has asserted.
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPUN0009I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
                'Sensor SMM Mode has asserted. (FQXSPUN0009I)',
                'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS trap',
                [$severity],
                $device
            );
        }
    }

    /**
     * Test LenovoXccAlert.php with priority values qualified by their snmptrapd type
     */
    public function testTypedPriorityValues(): void
    {
        $device = Device::factory()->create();

        foreach ([['INTEGER: 0', Severity::Error], ['= INTEGER: 2', Severity::Warning], ['INTEGER: 8', Severity::Ok]] as [$priority, $severity]) {
            $this->assertTrapLogsMessage("$device->hostname
UDP: [$device->ip]:44298->[192.0.2.1]:162
SNMPv2-MIB::snmpTrapOID.0 LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS
DISMAN-EVENT-MIB::sysUpTimeInstance 130:0:33:44.44
LENOVO-XCC-ALERT-MIB::altDateTime Tue Dec  8 09:19:25 2026
LENOVO-XCC-ALERT-MIB::altMsgIDPrefix System - Other
LENOVO-XCC-ALERT-MIB::altPriority $priority
LENOVO-XCC-ALERT-MIB::altMsgText Sensor SMM Mode has asserted.
LENOVO-XCC-ALERT-MIB::altCommonEventID FQXSPUN0009I
LENOVO-XCC-ALERT-MIB::altDetectorID XCC
SNMP-COMMUNITY-MIB::snmpTrapAddress.0 $device->ip
SNMP-COMMUNITY-MIB::snmpTrapCommunity.0 public
SNMPv2-MIB::snmpTrapEnterprise.0 LENOVO-XCC-ALERT-MIB::lenovoXCCAlertMIB",
                'Sensor SMM Mode has asserted. (FQXSPUN0009I)',
                'Could not handle LENOVO-XCC-ALERT-MIB::lenovoSpTrapAppS trap',
                [$severity],
                $device
            );
        }
    }
}
