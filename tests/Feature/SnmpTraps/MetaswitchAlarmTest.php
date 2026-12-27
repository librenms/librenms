<?php

declare(strict_types=1);

/*
 * MetaswitchAlarmTest.php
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
 * Tests for METASWITCH-MIB::alarmTrap from Metaswitch MetaView Server.
 *
 * @package LibreNMS
 * @link https://www.librenms.org
 */

namespace LibreNMS\Tests\Feature\SnmpTraps;

use LibreNMS\Enum\Severity;

final class MetaswitchAlarmTest extends SnmpTrapTestCase
{
    public function testLineAlarmRaised(): void
    {
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 481:7:03:53.35
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapElementName BOONetworkElementConnSE.5/BOONetworkElementSE.default/BOOCallFeatureServerSE.1/BOOSubscriberConfigContainerSE/BOOIndividualLineContainerSE/BOOIndividualLineSE.5555550100
METASWITCH-MIB::alarmTrapElementInstance 0
METASWITCH-MIB::alarmTrapElementDisplayType Individual Line
METASWITCH-MIB::alarmTrapElementType 213
METASWITCH-MIB::alarmTrapDisplayName Individual Line 5555550100
METASWITCH-MIB::alarmTrapGroupDisplay Subscribers / Lines
METASWITCH-MIB::alarmTrapGroup 40
METASWITCH-MIB::alarmTrapSeverity 70
METASWITCH-MIB::alarmTrapAlarmType attentionRequired
METASWITCH-MIB::alarmTrapDescription A problem with the subscriber configuration is preventing a subscriber from making or receiving calls.
TRAP,
            'Metaswitch alarm raised: Individual Line 5555550100 [Subscribers / Lines] | severity=70 (unexpected) | A problem with the subscriber configuration is preventing a subscriber from making or receiving calls.',
            'Could not handle METASWITCH-MIB::alarmTrap raised trap',
            [Severity::Warning],
        );
    }

    public function testLineAlarmCleared(): void
    {
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 481:7:04:53.36
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapDisplayName Individual Line 5555550100
METASWITCH-MIB::alarmTrapGroupDisplay Subscribers / Lines
METASWITCH-MIB::alarmTrapSeverity 70
METASWITCH-MIB::alarmTrapAlarmType 1
METASWITCH-MIB::alarmTrapDescription A problem with the subscriber configuration is preventing a subscriber from making or receiving calls.
TRAP,
            'Metaswitch alarm cleared: Individual Line 5555550100 [Subscribers / Lines] | severity=70 (unexpected) | A problem with the subscriber configuration is preventing a subscriber from making or receiving calls.',
            'Could not handle METASWITCH-MIB::alarmTrap cleared trap',
            [Severity::Ok],
        );
    }

    public function testFatalAlarmIsError(): void
    {
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 12:1:00:00.00
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapDisplayName SIP Binding Carrier A
METASWITCH-MIB::alarmTrapGroupDisplay Trunks
METASWITCH-MIB::alarmTrapSeverity 90
METASWITCH-MIB::alarmTrapAlarmType attentionRequired(2)
METASWITCH-MIB::alarmTrapDescription The SIP binding is unavailable.
TRAP,
            'Metaswitch alarm raised: SIP Binding Carrier A [Trunks] | severity=90 (fatal) | The SIP binding is unavailable.',
            'Could not handle METASWITCH-MIB::alarmTrap fatal trap',
            [Severity::Error],
        );
    }

    public function testWrongTypeSeverityFromMvs(): void
    {
        // Real MVS traps: net-snmp flags the Unsigned32 objects as the wrong type.
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 481:7:45:53.59
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapElementInstance Wrong Type (should be Gauge32 or Unsigned32): 0
METASWITCH-MIB::alarmTrapElementType indLine
METASWITCH-MIB::alarmTrapDisplayName Individual Line 5555550100
METASWITCH-MIB::alarmTrapGroupDisplay Subscribers / Lines
METASWITCH-MIB::alarmTrapGroup subscribers
METASWITCH-MIB::alarmTrapSeverity Wrong Type (should be Gauge32 or Unsigned32): 80
METASWITCH-MIB::alarmTrapAlarmType attentionRequired
METASWITCH-MIB::alarmTrapDescription A problem with a subscriber's Access Device, or the media gateway, is
TRAP,
            "Metaswitch alarm raised: Individual Line 5555550100 [Subscribers / Lines] | severity=80 (error) | A problem with a subscriber's Access Device, or the media gateway, is",
            'Could not handle METASWITCH-MIB::alarmTrap wrong type trap',
            [Severity::Error],
        );
    }

    public function testDependentAlarmIsDowngraded(): void
    {
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 12:1:00:00.00
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapDisplayName SIP Trunk Carrier A
METASWITCH-MIB::alarmTrapSeverity 85
METASWITCH-MIB::alarmTrapAlarmType attendToDependent
TRAP,
            'Metaswitch alarm raised: SIP Trunk Carrier A | severity=85 (error) | caused by a dependent object',
            'Could not handle METASWITCH-MIB::alarmTrap dependent trap',
            [Severity::Notice],
        );
    }

    public function testDependentOperationalAlarmStaysNotice(): void
    {
        $this->assertTrapLogsMessage(<<<'TRAP'
{{ hostname }}
UDP: [{{ ip }}]:49152->[192.0.2.10]:162
DISMAN-EVENT-MIB::sysUpTimeInstance 12:1:00:00.00
SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
METASWITCH-MIB::alarmTrapDisplayName SIP Trunk Carrier A
METASWITCH-MIB::alarmTrapSeverity 65
METASWITCH-MIB::alarmTrapAlarmType attendToDependent
TRAP,
            'Metaswitch alarm raised: SIP Trunk Carrier A | severity=65 (operational) | caused by a dependent object',
            'Could not handle METASWITCH-MIB::alarmTrap dependent trap',
            [Severity::Notice],
        );
    }
}
