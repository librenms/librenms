<?php

/**
 * FunctionsTest.php
 *
 * tests functions in includes/functions.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2017 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DeviceAttrib;
use LibreNMS\Device\YamlDiscovery;
use LibreNMS\Enum\IntegerType;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Number;
use LibreNMS\Util\StringHelpers;

final class FunctionsTest extends TestCase
{
    public function testHex2Bin(): void
    {
        $this->assertEquals('Big 10 UP', hex2bin('426967203130205550'));
    }

    public function testSnmpHexstring(): void
    {
        $input = '4c 61 72 70 69 6e 67 20 34 20 55 00 0a';
        $this->assertEquals("Larping 4 U\n", StringHelpers::hexToAscii($input, ' '));
    }

    public function testDynamicDiscoveryGetValue(): void
    {
        $pre_cache = [
            'firstdata' => [
                0 => ['temp' => 1],
                1 => ['temp' => 2],
            ],
            'high' => [
                0 => ['high' => 3],
                1 => ['high' => 4],
            ],
            'table' => [
                0 => ['first' => 5, 'second' => 6],
                1 => ['first' => 7, 'second' => 8],
            ],
            'single' => ['something' => 9],
            'oneoff' => 10,
            'singletable' => [
                11 => ['singletable' => 'Pickle'],
            ],
            'doubletable' => [
                12 => ['doubletable' => 'Mustard'],
                13 => ['doubletable' => 'BBQ'],
            ],
        ];

        $data = ['value' => 'temp', 'oid' => 'firstdata'];
        $this->assertNull(YamlDiscovery::getValueFromData('missing', 0, $data, $pre_cache));
        $this->assertSame('yar', YamlDiscovery::getValueFromData('default', 0, $data, $pre_cache, 'yar'));
        $this->assertSame(2, YamlDiscovery::getValueFromData('value', 1, $data, $pre_cache));

        $data = ['oid' => 'high'];
        $this->assertSame(3, YamlDiscovery::getValueFromData('high', 0, $data, $pre_cache));

        $data = ['oid' => 'table'];
        $this->assertSame(5, YamlDiscovery::getValueFromData('first', 0, $data, $pre_cache));
        $this->assertSame(7, YamlDiscovery::getValueFromData('first', 1, $data, $pre_cache));
        $this->assertSame(6, YamlDiscovery::getValueFromData('second', 0, $data, $pre_cache));
        $this->assertSame(8, YamlDiscovery::getValueFromData('second', 1, $data, $pre_cache));

        $this->assertSame(9, YamlDiscovery::getValueFromData('single', 0, $data, $pre_cache));
        $this->assertSame(10, YamlDiscovery::getValueFromData('oneoff', 3, $data, $pre_cache));
        $this->assertSame('Pickle', YamlDiscovery::getValueFromData('singletable', 11, $data, $pre_cache));
        $this->assertSame('BBQ', YamlDiscovery::getValueFromData('doubletable', 13, $data, $pre_cache));
    }

    public function testNumberCast(): void
    {
        $this->assertSame(-14.3, Number::cast(-14.3));
        $this->assertSame(0, Number::cast('b -35')); // cast must start with the number as old style php cast did
        $this->assertSame(0, Number::cast('0 43 51'));
        $this->assertSame(14.35, Number::cast('14.35 a'));
        $this->assertSame(-43.332, Number::cast('-43.332 a'));
        $this->assertSame(-12325234523.43, Number::cast('-12325234523.43asdf'));
        $this->assertSame(1, Number::cast(1.0));
        $this->assertSame(2, Number::cast('2.000'));
    }

    public function testNumberAsUnsigned(): void
    {
        $this->assertSame(42, Number::constrainInteger('42', IntegerType::Int32));  /** @phpstan-ignore-line */
        $this->assertSame(2147483647, Number::constrainInteger(2147483647, IntegerType::Int32));
        $this->assertSame(-2147483648, Number::constrainInteger(2147483648, IntegerType::Int32));
        $this->assertSame(-2147483647, Number::constrainInteger(2147483649, IntegerType::Int32));
        $this->assertSame(-1, Number::constrainInteger(4294967295, IntegerType::Int32));
        $this->assertSame(-3757, Number::constrainInteger(61779, IntegerType::Int16));
        $this->assertSame(0, Number::constrainInteger(0, IntegerType::Uint32));
        $this->assertSame(42, Number::constrainInteger(42, IntegerType::Uint32));
        $this->assertSame(4294967252, Number::constrainInteger(-42, IntegerType::Uint32));
        $this->assertSame(2147483648, Number::constrainInteger(-2147483646, IntegerType::Uint32));
        $this->assertSame(2147483647, Number::constrainInteger(-2147483647, IntegerType::Uint32));
        $this->assertSame(2147483646, Number::constrainInteger(-2147483648, IntegerType::Uint32));
        $this->assertSame(2147483645, Number::constrainInteger(-2147483649, IntegerType::Uint32));
    }

    public function testNumberAsUnsignedValueExceedsMaxUnsignedValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // Exceeds the maximum representable value for a 16-bit unsigned integer
        Number::constrainInteger(4294967296, IntegerType::Int16);
    }

    public function testPortFillMissingAndTrimRespectsIfAliasOverrideWithoutIfName(): void
    {
        $device = $this->fakeDeviceWithAttribs(['ifName:Port 1' => 1]);

        // device without ifXTable: no ifName or ifAlias, override stored under the ifName filled from ifDescr
        $port = ['ifDescr' => 'Port 1', 'ifName' => '', 'ifAlias' => ''];
        port_fill_missing_and_trim($port, $device);

        $this->assertSame('Port 1', $port['ifName']);
        $this->assertSame('Port 1', $port['ifDescr']);
        $this->assertArrayNotHasKey('ifAlias', $port);
    }

    public function testPortFillMissingAndTrimFillsIfAliasWithoutOverride(): void
    {
        $device = $this->fakeDeviceWithAttribs([]);

        $port = ['ifDescr' => 'Port 1', 'ifName' => '', 'ifAlias' => ''];
        port_fill_missing_and_trim($port, $device);

        $this->assertSame('Port 1', $port['ifName']);
        $this->assertSame('Port 1', $port['ifAlias']);
    }

    public function testPortFillMissingAndTrimRespectsIfAliasOverride(): void
    {
        $device = $this->fakeDeviceWithAttribs(['ifName:Gi0/1' => 1]);

        $port = ['ifDescr' => 'GigabitEthernet0/1', 'ifName' => 'Gi0/1', 'ifAlias' => ''];
        port_fill_missing_and_trim($port, $device);

        $this->assertSame('Gi0/1', $port['ifName']);
        $this->assertArrayNotHasKey('ifAlias', $port);
    }

public function testIfXEntryCoverageRequiresEveryPollablePortAndCounter(): void
{
    $ports = [
        1 => ['ifIndex' => 1, 'deleted' => 0, 'disabled' => 0],
        2 => ['ifIndex' => 2, 'deleted' => 0, 'disabled' => 0],
    ];
    $complete = [
        1 => ['ifHCInOctets' => 0, 'ifHCOutOctets' => '0', 'ifHighSpeed' => 100],
        2 => ['ifHCInOctets' => 0, 'ifHCOutOctets' => 0, 'ifHighSpeed' => 0],
    ];

    $this->assertTrue(has_complete_if_x_entry($complete, $ports));
    $this->assertFalse(has_complete_if_x_entry(array_slice($complete, 0, 1, true), $ports));

    unset($complete[2]['ifHCOutOctets']);
    $this->assertFalse(has_complete_if_x_entry($complete, $ports));
}

public function testIfXEntryCoverageIgnoresDeletedAndDisabledPorts(): void
{
    $ports = [
        1 => ['ifIndex' => 1, 'deleted' => 0, 'disabled' => 0],
        2 => ['ifIndex' => 2, 'deleted' => 1, 'disabled' => 0],
        3 => ['ifIndex' => 3, 'deleted' => 0, 'disabled' => 1],
    ];

    $this->assertTrue(has_complete_if_x_entry([
        1 => ['ifHCInOctets' => 0, 'ifHCOutOctets' => 0, 'ifHighSpeed' => 100],
    ], $ports));
    $this->assertFalse(has_complete_if_x_entry([], [
        1 => ['ifIndex' => 1, 'deleted' => 1, 'disabled' => 0],
    ]));
}

public function testNtronNt24kFirmwareGuard(): void
{
    $device = ['os' => 'ntron', 'sysDescr' => 'N-Tron NT24k-16TX, v2.2.3'];

    $this->assertTrue(is_ntron_nt24k_v223($device));
    $this->assertTrue(is_ntron_nt24k_v223([...$device, 'sysDescr' => 'N-Tron NT-24K-8TX, 2.2.3']));
    $this->assertFalse(is_ntron_nt24k_v223([...$device, 'sysDescr' => 'N-Tron NT24k-16TX, v2.2.2']));
    $this->assertFalse(is_ntron_nt24k_v223([...$device, 'sysDescr' => 'N-Tron 714FX6, v2.2.3']));
    $this->assertFalse(is_ntron_nt24k_v223([...$device, 'sysDescr' => '']));
    $this->assertFalse(is_ntron_nt24k_v223([...$device, 'os' => 'other']));
}

    /**
     * @param  array<string, int>  $attribs
     * @return array<string, mixed>
     */
    private function fakeDeviceWithAttribs(array $attribs): array
    {
        $device = new Device(['hostname' => 'test.example.com']);
        $device->device_id = 1;
        $device->setRelation('attribs', collect($attribs)->map(fn ($value, $type) => new DeviceAttrib([
            'attrib_type' => $type,
            'attrib_value' => $value,
        ]))->values());
        DeviceCache::fake($device);

        return ['device_id' => $device->device_id];
    }
}
