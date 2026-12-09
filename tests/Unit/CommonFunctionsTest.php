<?php

/**
 * CommonFunctionsTest.php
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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2016 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Str;
use LibreNMS\Enum\PortAssociationMode;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Clean;
use LibreNMS\Util\StringHelpers;
use LibreNMS\Util\Validate;

final class CommonFunctionsTest extends TestCase
{
    public function testStrContains(): void
    {
        $data = 'This is a test. Just Testing.';

        $this->assertTrue(Str::contains($data, 'Just'));
        $this->assertFalse(Str::contains($data, 'just'));

        $this->assertTrue(Str::contains($data, 'juSt', ignoreCase: true));
        $this->assertFalse(Str::contains($data, 'nope', ignoreCase: true));

        $this->assertTrue(Str::contains($data, ['not', 'this', 'This']));
        $this->assertFalse(Str::contains($data, ['not', 'this']));

        $this->assertTrue(Str::contains($data, ['not', 'thIs'], ignoreCase: true));
        $this->assertFalse(Str::contains($data, ['not', 'anything'], ignoreCase: true));
    }

    public function testStartsWith(): void
    {
        $data = 'This is a test. Just Testing that.';

        $this->assertTrue(Str::startsWith($data, 'This'));
        $this->assertFalse(Str::startsWith($data, 'this'));

        $this->assertTrue(Str::startsWith($data, ['this', 'Test', 'This']));
        $this->assertFalse(Str::startsWith($data, ['this', 'Test']));
    }

    public function testEndsWith(): void
    {
        $data = 'This is a test. Just Testing';

        $this->assertTrue(Str::endsWith($data, 'Testing'));
        $this->assertFalse(Str::endsWith($data, 'testing'));

        $this->assertTrue(Str::endsWith($data, ['this', 'Testing', 'This']));
        $this->assertFalse(Str::endsWith($data, ['this', 'Test']));
    }

    public function testRrdDescriptions(): void
    {
        $data = 'Toner, S/N:CR_UM-16021314488.';
        $this->assertEquals('Toner, S/N CR_UM-16021314488.', \LibreNMS\Data\Store\Rrd::safeDescr($data));

        $this->assertEquals('eth0\\: up  ', \LibreNMS\Data\Store\Rrd::fixedSafeDescr('eth0: up', 10));
        $this->assertEquals('xinfo /tmp/a.rrd     ', \LibreNMS\Data\Store\Rrd::fixedSafeDescr("x\"\ninfo '/tmp/a.rrd'\r", 20));
    }

    public function testSetNull(): void
    {
        $this->assertNull(set_null('BAD-DATA'));
        $this->assertEquals(0, set_null(0));
        $this->assertEquals(25, set_null(25));
        $this->assertEquals(-25, set_null(-25));
        $this->assertEquals(99, set_null(' ', 99));
        $this->assertNull(set_null(-25, null, 0));
        $this->assertEquals(2, set_null(2, 0, 2));
    }

    public function testDisplay(): void
    {
        $this->assertEquals('&lt;html&gt;string&lt;/html&gt;', Clean::html('<html>string</html>', []));
        $this->assertEquals('&lt;script&gt;alert("test")&lt;/script&gt;', Clean::html('<script>alert("test")</script>', []));
        $this->assertEquals("Is your name O'reilly?", Clean::html("Is your name O\'reilly?", []));
        $this->assertEquals("Is your name O'reilly?", Clean::html("Is your name O\'reilly?"));
        $this->assertEquals('', Clean::html(''));
        $this->assertEquals('', Clean::html(null));

        $tmp_config = [
            'HTML.Allowed' => 'b,iframe,i,ul,li,h1,h2,h3,h4,br,p',
            'HTML.Trusted' => true,
            'HTML.SafeIframe' => true,
        ];

        $this->assertEquals('<b>Bold</b>', Clean::html('<b>Bold</b>', $tmp_config));
        $this->assertEquals('', Clean::html('<script>alert("test")</script>', $tmp_config));
    }

    public function testStringToClass(): void
    {
        $this->assertSame('LibreNMS\OS\Os', StringHelpers::toClass('OS', 'LibreNMS\\OS\\'));
        $this->assertSame('SpacesName', StringHelpers::toClass('spaces name', null));
        $this->assertSame('DashName', StringHelpers::toClass('dash-name', null));
        $this->assertSame('UnderscoreName', StringHelpers::toClass('underscore_name', null));
        $this->assertSame('LibreNMS\\AllOfThemName', StringHelpers::toClass('all OF-thEm_NaMe', 'LibreNMS\\'));
    }

    public function testIsValidHostname(): void
    {
        $this->assertTrue(Validate::hostname('a'), 'a');
        $this->assertTrue(Validate::hostname('a.'), 'a.');
        $this->assertTrue(Validate::hostname('0'), '0');
        $this->assertTrue(Validate::hostname('a.b'), 'a.b');
        $this->assertTrue(Validate::hostname('localhost'), 'localhost');
        $this->assertTrue(Validate::hostname('google.com'), 'google.com');
        $this->assertTrue(Validate::hostname('news.google.co.uk'), 'news.google.co.uk');
        $this->assertTrue(Validate::hostname('xn--fsqu00a.xn--0zwm56d'), 'xn--fsqu00a.xn--0zwm56d');
        $this->assertTrue(Validate::hostname('www.averylargedomainthatdoesnotreallyexist.com'), 'www.averylargedomainthatdoesnotreallyexist.com');
        $this->assertTrue(Validate::hostname('cont-ains.h-yph-en-s.com'), 'cont-ains.h-yph-en-s.com');
        $this->assertTrue(Validate::hostname('cisco-3750x'), 'cisco-3750x');
        $this->assertTrue(Validate::hostname('cisco_3750x'), 'cisco_3750x');
        $this->assertFalse(Validate::hostname('goo gle.com'), 'goo gle.com');
        $this->assertFalse(Validate::hostname('google..com'), 'google..com');
        $this->assertFalse(Validate::hostname('google.com '), 'google.com ');
        $this->assertFalse(Validate::hostname('google-.com'), 'google-.com');
        $this->assertFalse(Validate::hostname('.google.com'), '.google.com');
        $this->assertFalse(Validate::hostname('..google.com'), '..google.com');
        $this->assertFalse(Validate::hostname('<script'), '<script');
        $this->assertFalse(Validate::hostname('alert('), 'alert(');
        $this->assertFalse(Validate::hostname('.'), '.');
        $this->assertFalse(Validate::hostname('..'), '..');
        $this->assertFalse(Validate::hostname(' '), 'Just a space');
        $this->assertFalse(Validate::hostname('-'), '-');
        $this->assertFalse(Validate::hostname(''), 'Empty string');
    }

    public function testFormatHostname(): void
    {
        $device_dns = [
            'hostname' => 'test.librenms.org',
            'sysName' => 'Testing DNS',
        ];
        $invalid_dns = [
            'hostname' => 'Not DNS',
            'sysName' => 'Testing Invalid DNS',
        ];
        $device_ip = [
            'hostname' => '192.168.1.2',
            'sysName' => 'Testing IP',
        ];
        $invalid_ip = [
            'hostname' => '256.168.1.2',
            'sysName' => 'Testing Invalid IP',
        ];
        $custom_display = [
            'hostname' => 'test.librenms.org',
            'sysName' => 'sysName',
            'display' => 'Custom Display ({{ $hostname }} {{ $sysName }})',
        ];

        // default {{ $hostname }}
        LibrenmsConfig::set('device_display_default', null);
        $this->assertEquals('test.librenms.org', format_hostname($device_dns));
        $this->assertEquals('Not DNS', format_hostname($invalid_dns));
        $this->assertEquals('192.168.1.2', format_hostname($device_ip));
        $this->assertEquals('256.168.1.2', format_hostname($invalid_ip));
        $this->assertEquals('Custom Display (test.librenms.org sysName)', format_hostname($custom_display));

        // ip to sysname
        LibrenmsConfig::set('device_display_default', '{{ $sysName_fallback }}');
        $this->assertEquals('test.librenms.org', format_hostname($device_dns));
        $this->assertEquals('Not DNS', format_hostname($invalid_dns));
        $this->assertEquals('Testing IP', format_hostname($device_ip));
        $this->assertEquals('256.168.1.2', format_hostname($invalid_ip));
        $this->assertEquals('Custom Display (test.librenms.org sysName)', format_hostname($custom_display));

        // sysname
        LibrenmsConfig::set('device_display_default', '{{ $sysName }}');
        $this->assertEquals('Testing DNS', format_hostname($device_dns));
        $this->assertEquals('Testing Invalid DNS', format_hostname($invalid_dns));
        $this->assertEquals('Testing IP', format_hostname($device_ip));
        $this->assertEquals('Testing Invalid IP', format_hostname($invalid_ip));
        $this->assertEquals('Custom Display (test.librenms.org sysName)', format_hostname($custom_display));

        // custom
        $custom_ip = ['display' => 'IP: {{ $ip }}', 'hostname' => '1.1.1.1', 'ip' => '2.2.2.2'];
        $this->assertEquals('IP: 1.1.1.1', format_hostname($custom_ip));
        $custom_ip['hostname'] = 'not_ip';
        $this->assertEquals('IP: 2.2.2.2', format_hostname($custom_ip));
        $custom_ip['overwrite_ip'] = '3.3.3.3';
        $this->assertEquals('IP: 3.3.3.3', format_hostname($custom_ip));
    }

    public function testPortAssociation(): void
    {
        $modes = [
            1 => 'ifIndex',
            2 => 'ifName',
            3 => 'ifDescr',
            4 => 'ifAlias',
        ];

        $this->assertEquals($modes, PortAssociationMode::getModes());
        $this->assertEquals('ifIndex', PortAssociationMode::getName(1));
        $this->assertEquals(1, PortAssociationMode::getId('ifIndex'));
        $this->assertNull(PortAssociationMode::getName(666));
        $this->assertNull(PortAssociationMode::getId('lucifer'));
    }

    public function testIfAliasPortAssociation(): void
    {
        // As built by get_ports_mapped(): ports without an alias of their own store ifDescr as ifAlias
        $ports_mapped = ['maps' => [
            'ifAlias' => ['eth0' => 2, 'customer@example.net' => 3, 'uplink' => 5],
            'ifAliasFallback' => ['eth0' => 1, 'wg0' => 4],
        ]];

        // empty alias: matched on ifDescr, not on another port's real alias
        $this->assertSame(1, get_port_id($ports_mapped, ['ifIndex' => 1, 'ifName' => 'eth0', 'ifDescr' => 'eth0', 'ifAlias' => ''], 'ifAlias'));
        $this->assertSame(2, get_port_id($ports_mapped, ['ifIndex' => 2, 'ifName' => 'eth1', 'ifDescr' => 'eth1', 'ifAlias' => 'eth0'], 'ifAlias'));
        // alias equal to ifDescr (restored stored fallback or copied by the device): the port stored under that ifDescr wins
        $this->assertSame(1, get_port_id($ports_mapped, ['ifIndex' => 1, 'ifName' => 'eth0', 'ifDescr' => 'eth0', 'ifAlias' => 'eth0'], 'ifAlias'));
        // explicit alias still matched after the port's ifDescr changed to the same value
        $this->assertSame(5, get_port_id($ports_mapped, ['ifIndex' => 5, 'ifName' => 'uplink', 'ifDescr' => 'uplink', 'ifAlias' => 'uplink'], 'ifAlias'));
        // alias equal to the port's own ifDescr, no explicit alias with that value
        $this->assertSame(4, get_port_id($ports_mapped, ['ifIndex' => 4, 'ifName' => 'wg0', 'ifDescr' => 'wg0', 'ifAlias' => 'wg0'], 'ifAlias'));
        // same alias on another ifIndex (e.g. a PPP session that reconnected), surrounding spaces ignored
        $this->assertSame(3, get_port_id($ports_mapped, ['ifIndex' => 9, 'ifName' => 'Vi3.7', 'ifDescr' => 'Virtual-Access3.7', 'ifAlias' => 'customer@example.net '], 'ifAlias'));
        // empty ifDescr falls back to ifName, as port_fill_missing_and_trim() does
        $this->assertSame(4, get_port_id($ports_mapped, ['ifIndex' => 4, 'ifName' => 'wg0', 'ifDescr' => '', 'ifAlias' => ''], 'ifAlias'));
        // unknown alias: new port
        $this->assertNull(get_port_id($ports_mapped, ['ifIndex' => 10, 'ifName' => 'Vi3.8', 'ifDescr' => 'Virtual-Access3.8', 'ifAlias' => 'other@example.net'], 'ifAlias'));
    }
}
