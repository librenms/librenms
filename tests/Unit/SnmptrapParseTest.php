<?php

declare(strict_types=1);

/**
 * SnmptrapParseTest.php
 *
 * Parsing of the raw text snmptrapd passes to snmptrap.php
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

namespace LibreNMS\Tests\Unit;

use LibreNMS\Snmptrap\Trap;
use LibreNMS\Tests\TestCase;

final class SnmptrapParseTest extends TestCase
{
    public function testSingleLineValues(): void
    {
        $trap = new Trap(<<<'TRAP'
            host.example.com
            UDP: [192.0.2.10]:161->[192.0.2.1]:162
            DISMAN-EVENT-MIB::sysUpTimeInstance 1:2:03:04.05
            SNMPv2-MIB::snmpTrapOID.0 IF-MIB::linkDown
            IF-MIB::ifDescr.3 "ether3"
            IF-MIB::ifAlias.3 ""
            TRAP);

        $this->assertSame('192.0.2.10', $trap->ip);
        $this->assertSame('IF-MIB::linkDown', $trap->getTrapOid());
        $this->assertSame('ether3', $trap->getOidData('IF-MIB::ifDescr.3'));
        $this->assertSame('', $trap->getOidData('IF-MIB::ifAlias.3'));
        $this->assertSame([
            'DISMAN-EVENT-MIB::sysUpTimeInstance',
            'SNMPv2-MIB::snmpTrapOID.0',
            'IF-MIB::ifDescr.3',
            'IF-MIB::ifAlias.3',
        ], $trap->findOids('::'));
    }

    public function testMultiLineStringIsOneValue(): void
    {
        // shaped like a Metaswitch MetaView alarmTrap: the description has line breaks and a blank line
        $trap = new Trap(<<<'TRAP'
            mvs.example.com
            UDP: [192.0.2.20]:161->[192.0.2.1]:162
            SNMPv2-MIB::snmpTrapOID.0 METASWITCH-MIB::alarmTrap
            METASWITCH-MIB::alarmTrapDisplayName "Individual Line 5555550100"
            METASWITCH-MIB::alarmTrapDescription "A problem with the subscriber configuration, or the specified Access
            Device, is preventing a subscriber from making or receiving calls.

            Subscriber's Directory Number   = 5555550100"
            METASWITCH-MIB::alarmTrapCause "The subscriber may be configured to use the same Access Line as another."
            TRAP);

        $this->assertSame(
            "A problem with the subscriber configuration, or the specified Access\nDevice, is preventing a subscriber from making or receiving calls.\n\nSubscriber's Directory Number   = 5555550100",
            str_replace(PHP_EOL, "\n", $trap->getOidData('METASWITCH-MIB::alarmTrapDescription'))
        );
        $this->assertSame('The subscriber may be configured to use the same Access Line as another.', $trap->getOidData('METASWITCH-MIB::alarmTrapCause'));
        $this->assertSame([
            'SNMPv2-MIB::snmpTrapOID.0',
            'METASWITCH-MIB::alarmTrapDisplayName',
            'METASWITCH-MIB::alarmTrapDescription',
            'METASWITCH-MIB::alarmTrapCause',
        ], $trap->findOids('::'), 'continuation lines must not become oids');
    }

    public function testEscapedQuoteAtLineEndDoesNotEndTheString(): void
    {
        $trap = new Trap(<<<'TRAP'
            host.example.com
            UDP: [192.0.2.10]:161->[192.0.2.1]:162
            SNMPv2-MIB::snmpTrapOID.0 EXAMPLE-MIB::exampleTrap
            EXAMPLE-MIB::exampleText.0 "first line ends with a quote \"
            second line"
            EXAMPLE-MIB::exampleOther.0 "x"
            TRAP);

        $this->assertSame('first line ends with a quote \"' . PHP_EOL . 'second line', $trap->getOidData('EXAMPLE-MIB::exampleText.0'));
        $this->assertSame('x', $trap->getOidData('EXAMPLE-MIB::exampleOther.0'));
    }

    public function testUnitsAfterTheClosingQuoteDoNotSwallowTheNextOid(): void
    {
        // net-snmp prints the units of an object after the closing quote
        $trap = new Trap(<<<'TRAP'
            host.example.com
            UDP: [192.0.2.10]:161->[192.0.2.1]:162
            SNMPv2-MIB::snmpTrapOID.0 EXAMPLE-MIB::exampleTrap
            EXAMPLE-MIB::exampleUtil.0 "75" percent
            EXAMPLE-MIB::exampleThreshold.0 80
            EXAMPLE-MIB::exampleText.0 "first line
            second line" percent
            EXAMPLE-MIB::exampleOther.0 "x"
            TRAP);

        $this->assertStringStartsWith('75', $trap->getOidData('EXAMPLE-MIB::exampleUtil.0'));
        $this->assertStringNotContainsString('exampleThreshold', $trap->getOidData('EXAMPLE-MIB::exampleUtil.0'));
        $this->assertSame('80', $trap->getOidData('EXAMPLE-MIB::exampleThreshold.0'));
        $this->assertSame('x', $trap->getOidData('EXAMPLE-MIB::exampleOther.0'));
    }

    public function testOidWithoutValueAndBlankLines(): void
    {
        $trap = new Trap(<<<'TRAP'
            host.example.com
            UDP: [192.0.2.10]:161->[192.0.2.1]:162
            SNMPv2-MIB::snmpTrapOID.0 EXAMPLE-MIB::exampleTrap

            EXAMPLE-MIB::exampleEmpty.0
            EXAMPLE-MIB::exampleOther.0 5
            TRAP);

        $this->assertSame('', $trap->getOidData('EXAMPLE-MIB::exampleEmpty.0'));
        $this->assertSame('5', $trap->getOidData('EXAMPLE-MIB::exampleOther.0'));
        $this->assertSame([
            'SNMPv2-MIB::snmpTrapOID.0',
            'EXAMPLE-MIB::exampleEmpty.0',
            'EXAMPLE-MIB::exampleOther.0',
        ], $trap->findOids('::'));
    }
}
