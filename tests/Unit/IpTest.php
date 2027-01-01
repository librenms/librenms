<?php

declare(strict_types=1);

/**
 * IpTest.php
 *
 * Tests Util\IP classes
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

use LibreNMS\Tests\TestCase;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use LibreNMS\Util\IPv6;

final class IpTest extends TestCase
{
    public function testIsValid(): void
    {
        $this->assertTrue(IP::isValid('192.168.0.1'));
        $this->assertTrue(IP::isValid('192.168.0.1'));
        $this->assertTrue(IP::isValid('2001:4860:4860::8888'));
        $this->assertTrue(IPv4::isValid('192.168.0.1'));
        $this->assertTrue(IPv6::isValid('2001:4860:4860::8888'));
        $this->assertFalse(IPv4::isValid('2001:4860:4860::8888'));
        $this->assertFalse(IPv6::isValid('192.168.0.1'));
        $this->assertFalse(IP::isValid('not_an_ip'));

        $this->assertTrue(IP::isValid('0:0:0:0:0:0:a9fe:901'));
        $this->assertTrue(IPv6::isValid('0:0:0:0:0:0:a9fe:901'));
        $this->assertFalse(IPv4::isValid('0:0:0:0:0:0:a9fe:901'));
        $this->assertTrue(IP::isValid('::169.254.12.3'));
        $this->assertTrue(IP::isValid('::ffff:169.254.12.3'));

        $this->assertTrue(IPv4::isValid('8.8.8.8', true));
        $this->assertTrue(IP::isValid('8.8.8.8', true));
        $this->assertTrue(IPv4::isValid('192.168.0.1', true));
        $this->assertTrue(IPv6::isValid('FF81::', true));
        $this->assertFalse(IPv4::isValid('127.0.0.1', true));
        $this->assertFalse(IPv6::isValid('::1', true));
        $this->assertFalse(IP::isValid('169.254.1.1', true));
        $this->assertFalse(IP::isValid('fe80::1', true));
        $this->assertFalse(IPv4::isValid('fe80::1', true));
        $this->assertFalse(IP::isValid('Falafel', true));
    }

    /**
     * See https://github.com/librenms/librenms/pull/13468 for more info
     */
    public function testIsValidIPv6ExcludeReserved(): void
    {
        $this->assertFalse(IPv6::isValid('::1', true));
    }

    public function testIpv6IsLinkLocal(): void
    {
        $this->assertFalse(IP::parse('169.254.1.1')->isLinkLocal());
        $this->assertTrue(IP::parse('fe80::1')->isLinkLocal());
        $this->assertTrue(IP::parse('FE80::1')->isLinkLocal());
        $this->assertFalse(IP::parse('fe80:8000::1')->isLinkLocal());
        $this->assertFalse(IP::parse('febf::1')->isLinkLocal());
    }

    public function testIpParse(): void
    {
        $this->assertEquals('192.168.0.1', IP::parse('192.168.0.1'));
        $this->assertEquals('127.0.0.1', IP::parse('127.0.0.1'));
        $this->assertEquals('2001:db8:85a3::8a2e:370:7334', IP::parse('2001:db8:85a3::8a2e:370:7334'));
        $this->assertEquals('::1', IP::parse('::1'));

        $this->assertEquals('192.168.0.1', new IPv4('192.168.0.1'));
        $this->assertEquals('127.0.0.1', new IPv4('127.0.0.1'));
        $this->assertEquals('2001:db8:85a3::8a2e:370:7334', new IPv6('2001:db8:85a3::8a2e:370:7334'));
        $this->assertEquals('::1', new IPv6('::1'));

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        new IPv6('192.168.0.1');
        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        new IPv6('127.0.0.1');
        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        new IPv4('2001:db8:85a3::8a2e:370:7334');
        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        new IPv4('::1');
    }

    public function testHexToIp(): void
    {
        $this->assertEquals('192.168.1.254', IP::fromHexString('c0 a8 01 fe'));
        $this->assertEquals('192.168.1.254', IP::fromHexString('c0a801fe'));
        $this->assertEquals('192.168.1.254', IP::fromHexString('c0 a8 01 fe '));
        $this->assertEquals('192.168.1.254', IP::fromHexString('"c0 a8 01 fe"'));
        $this->assertEquals('192.168.1.254', IP::fromHexString('192.168.1.254'));
        $this->assertEquals('62.40.125.125', IP::fromHexString('>(}}')); // stupid ascii encoded
        $this->assertEquals('32.65.97.126', IP::fromHexString(' Aa~'));
        $this->assertEquals('192.168.1.254', IP::fromHexString('c0  a8  01  fe'));

        $this->assertEquals('2001:db8::2:1', IP::fromHexString('2001:db8::2:1'));
        $this->assertEquals('2001:db8::2:1', IP::fromHexString('20 01 0d b8 00 00 00 00 00 00 00 00 00 02 00 01'));
        $this->assertEquals('2001:db8::2:1', IP::fromHexString('"20 01 0d b8 00 00 00 00 00 00 00 00 00 02 00 01"'));
        $this->assertEquals('2001:db8::2:1', IP::fromHexString('"20:01:0d:b8:00:00:00:00:00:00:00:00:00:02:00:01"'));
        $this->assertEquals('2001:db8::2:1', IP::fromHexString('"20.01.0d.b8.00.00.00.00.00.00.00.00.00.02.00.01"'));
        $this->assertEquals('2001:db8::2:1', IP::fromHexString('20010db8000000000000000000020001'));
        $this->assertEquals('3e28:7d7d:3e28:7d7d:3e28:7d7d:3e28:7d7d', IP::fromHexString('>(}}>(}}>(}}>(}}')); // stupid ascii encoded
        $this->assertEquals('2122:3031:3233:3435:3637:3839:4142:4344', IP::fromHexString('!"0123456789ABCD'));
        $this->assertNull(IP::fromHexString('192.168.1.1:5000', true));
        $this->assertNull(IP::fromHexString('0:11:22:33:44:55', true));

        $this->assertEquals('::', IP::fromHexString('00000000000000000000000000000000'));

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::fromHexString('c0 a8 01 01 fe');

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::fromHexString('20 01 0d b8 00 00 00 00 00 00 00 00 00 02 00 00 00 01');
    }

    public function testNetmask2Cidr(): void
    {
        $this->assertSame(32, IPv4::netmask2cidr('255.255.255.255'));
        $this->assertSame(30, IPv4::netmask2cidr('255.255.255.252'));
        $this->assertSame(26, IPv4::netmask2cidr('255.255.255.192'));
        $this->assertSame(16, IPv4::netmask2cidr('255.255.0.0'));
    }

    public function testIpInNetwork(): void
    {
        $this->assertTrue(IP::parse('192.168.1.0')->inNetwork('192.168.1.0/24'));
        $this->assertTrue(IP::parse('192.168.1.32')->inNetwork('192.168.1.0/24'));
        $this->assertTrue(IP::parse('192.168.1.254')->inNetwork('192.168.1.0/24'));
        $this->assertTrue(IP::parse('192.168.1.255')->inNetwork('192.168.1.0/24'));
        $this->assertFalse(IP::parse('192.168.1.1')->inNetwork('192.168.1.0'));
        $this->assertFalse(IP::parse('10.4.3.2')->inNetwork('192.168.1.0/16'));

        $this->assertTrue(IP::parse('::1')->inNetwork('::/64'));
        $this->assertTrue(IP::parse('2001:db7:85a3::8a2e:370:7334')->inNetwork('::/0'));
        $this->assertFalse(IP::parse('2001:db7:85a3::8a2e:370:7334')->inNetwork('2001:db8:85a3::/64'));
        $this->assertTrue(IP::parse('2001:db8:85a3::8a2e:370:7334')->inNetwork('2001:db8:85a3::/64'));
        $this->assertTrue(IP::parse('2001:db8:85a3::8a2e:370:7334')->inNetwork('2001:db8:85a3::8a2e:370:7334/128'));
        $this->assertFalse(IP::parse('2001:db8:85a3::8a2e:370:7335')->inNetwork('2001:db8:85a3::8a2e:370:7334/128'));

        // a network of the other address family is never a match
        $this->assertFalse(IP::parse('8.8.8.8')->inNetwork('2001:630:50::/48'));
        $this->assertFalse(IP::parse('2001:630:50::1')->inNetwork('8.8.8.0/25'));
        $this->assertTrue(IP::parse('8.8.8.8')->inNetworks(['2001:630:50::/48', '8.8.8.0/25']));

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::parse('42')->inNetwork('192.168.1.0/4');

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::parse('192.168.1.256')->inNetwork('192.168.1.0/24');

        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::parse('192.168.1.0')->inNetwork('192.168.1.0');
    }

    public function testIpv6Compress(): void
    {
        $this->assertEquals('::1', IP::parse('0:0:0:0:0:0:0:1'));
        $this->assertSame('::1', IP::parse('0:0:0:0:0:0:0:1')->compressed());
        $this->assertSame('::', IP::parse('0:0:0:0:0:0:0:0')->compressed());
        $this->assertSame('::', IP::parse('0000:0000:0000:0000:0000:0000:0000:0000')->compressed());
        $this->assertSame('2001:db8:85a3::8a2e:370:7334', IP::parse('2001:0db8:85a3:0000:0000:8a2e:0370:7334')->compressed());
        $this->assertSame('::169.254.9.1', IP::parse('0:0:0:0:0:0:a9fe:901')->compressed());
        $this->assertSame('::169.254.12.3', IP::parse('::169.254.12.3')->compressed());
        $this->assertSame('::ffff:169.254.12.3', IP::parse('::ffff:169.254.12.3')->compressed());
    }

    public function testIpv6Uncompress(): void
    {
        $this->assertSame('0000:0000:0000:0000:0000:0000:0000:0001', IP::parse('::1')->uncompressed());
        $this->assertSame('0000:0000:0000:0000:0000:0000:0000:0000', IP::parse('::')->uncompressed());
        $this->assertSame('2001:0db8:85a3:0000:0000:8a2e:0370:7334', IP::parse('2001:db8:85a3::8a2e:370:7334')->uncompressed());
        $this->assertSame('2001:0db8:85a3:0001:0001:8a2e:0370:7334', IP::parse('2001:db8:85a3:1:1:8a2e:370:7334')->uncompressed());
        $this->assertSame('0000:0000:0000:0000:0000:0000:a9fe:0901', IP::parse('0:0:0:0:0:0:a9fe:901')->uncompressed());
        $this->assertSame('0000:0000:0000:0000:0000:0000:a9fe:0c03', IP::parse('::169.254.12.3')->uncompressed());
        $this->assertSame('0000:0000:0000:0000:0000:ffff:a9fe:0c03', IP::parse('::ffff:169.254.12.3')->uncompressed());
    }

    public function testNetworkFromIp(): void
    {
        $this->assertSame('192.168.1.0/24', IP::parse('192.168.1.34')->getNetwork(24));
        $this->assertSame('192.168.1.0/24', IP::parse('192.168.1.0/24')->getNetwork());
        $this->assertSame('192.168.1.0/24', IP::parse('192.168.1.255/24')->getNetwork());
        $this->assertSame('192.168.1.0', IP::parse('192.168.1.34')->getNetworkAddress(24));
        $this->assertSame('192.168.16.0/20', IP::parse('192.168.23.45')->getNetwork(20));

        $this->assertSame('2001:db8:85a3::/64', IP::parse('2001:db8:85a3:0:341a:8a2e:0370:7334')->getNetwork(64));
        $this->assertSame('2001:db8:85a3:3400::/54', IP::parse('2001:db8:85a3:369a::370:7334/54')->getNetwork());
        $this->assertSame('2001:db8:85a3:3600::/55', IP::parse('2001:db8:85a3:369a::370:7334/55')->getNetwork());
        $this->assertSame('2001:db8:85a3:341a::370:7334/128', IP::parse('2001:db8:85a3:341a::370:7334')->getNetwork());
        $this->assertSame('2001:db8:85a3:341a::370:7334', IP::parse('2001:db8:85a3:341a::370:7334/128')->getNetworkAddress());
    }

    public function testIterateIpv4Network(): void
    {
        $this->assertSame(
            ['192.0.2.1', '192.0.2.2'],
            iterator_to_array(IP::parse('192.0.2.2/30'))
        );
        $this->assertSame(['192.0.2.1'], iterator_to_array(IP::parse('192.0.2.1')));
        $this->assertSame(['192.0.2.0', '192.0.2.1'], iterator_to_array(IP::parse('192.0.2.0/31')));
    }

    public function testIterateIpv6Network(): void
    {
        $this->assertSame(
            ['2001:db8::1', '2001:db8::2'],
            iterator_to_array(IP::parse('2001:db8::2/126'))
        );
        $this->assertSame(['2001:db8::1'], iterator_to_array(IP::parse('2001:db8::1')));
        $this->assertSame(['2001:db8::', '2001:db8::1'], iterator_to_array(IP::parse('2001:db8::/127')));
    }

    public function testNetworkIterationIsLazy(): void
    {
        $addresses = IP::parse('2001:db8::/64')->getIterator();

        $this->assertSame('2001:db8::1', $addresses->current());
        $addresses->next();
        $this->assertSame('2001:db8::2', $addresses->current());
    }

    public function testAddressCount(): void
    {
        foreach (['192.0.2.0/24', '192.0.2.0/31', '192.0.2.1/32', '2001:db8::/120', '2001:db8::/127', '2001:db8::1/128'] as $network) {
            $ip = IP::parse($network);
            $this->assertSame(iterator_count($ip), $ip->addressCount(), $network);
        }

        $this->assertSame(2 ** 64 - 2, IP::parse('2001:db8::/64')->addressCount());
    }

    public function testCovers(): void
    {
        $covers = fn (string $network, string $other) => IP::parse($network)->includes(IP::parse($other));

        $this->assertTrue($covers('192.0.2.0/24', '192.0.2.0/24'));
        $this->assertTrue($covers('192.0.2.0/24', '192.0.2.128/25'));
        $this->assertTrue($covers('192.0.2.0/24', '192.0.2.5'));
        $this->assertFalse($covers('192.0.2.0/25', '192.0.2.0/24'));
        $this->assertFalse($covers('192.0.2.0/24', '192.0.3.0/24'));
        // the network and broadcast addresses are not yielded
        $this->assertFalse($covers('192.0.2.0/24', '192.0.2.0'));
        $this->assertFalse($covers('192.0.2.0/24', '192.0.2.254/31'));
        $this->assertTrue($covers('192.0.2.0/24', '192.0.2.254'));
        $this->assertTrue($covers('192.0.2.0/31', '192.0.2.0'));

        $this->assertTrue($covers('2001:db8::/64', '2001:db8::5'));
        $this->assertFalse($covers('2001:db8::/64', '2001:db8::'));
        $this->assertFalse($covers('2001:db8::/64', '2001:db8:1::/64'));
        // compared within an address family only
        $this->assertFalse($covers('::/0', '192.0.2.5'));
        $this->assertFalse($covers('0.0.0.0/0', '::1'));
    }

    public function testInvalidCidr(): void
    {
        $this->expectException(\LibreNMS\Exceptions\InvalidIpException::class);
        IP::parse('192.0.2.1/33');
    }

    public function testParseRange(): void
    {
        $this->assertSame(
            [(string) inet_pton('192.0.2.0'), (string) inet_pton('192.0.2.255')],
            IP::parseRange('192.0.2.0/24')
        );
        $this->assertSame(
            [(string) inet_pton('192.0.2.5'), (string) inet_pton('192.0.2.5')],
            IP::parseRange('192.0.2.5')
        );
        $this->assertSame(
            [(string) inet_pton('192.0.2.5'), (string) inet_pton('192.0.2.9')],
            IP::parseRange('192.0.2.5-192.0.2.9')
        );
        $this->assertSame(
            [(string) inet_pton('192.0.2.5'), (string) inet_pton('192.0.2.9')],
            IP::parseRange('192.0.2.9-192.0.2.5')
        );
        // ranges whose packed form looks like a number are still ordered bytewise
        $this->assertSame(
            [(string) inet_pton('49.101.53.48'), (string) inet_pton('57.57.57.57')],
            IP::parseRange('49.101.53.48-57.57.57.57')
        );
        $this->assertSame(
            [(string) inet_pton('49.101.53.48'), (string) inet_pton('57.57.57.57')],
            IP::parseRange('57.57.57.57-49.101.53.48')
        );
        $this->assertSame(
            [(string) inet_pton('2001:db8::'), (string) inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')],
            IP::parseRange('2001:db8::/32')
        );
        $this->assertSame(
            [(string) inet_pton('2001:db8::1'), (string) inet_pton('2001:db8::9')],
            IP::parseRange('2001:db8::1-2001:db8::9')
        );
    }

    public function testParseRangeRejectsInvalidValues(): void
    {
        foreach (['192.0.2.1/33', 'not-an-address', '192.0.2.5-192.0.2.999', '192.0.2.5-2001:db8::1', '192.0.2.5-', '-192.0.2.5'] as $value) {
            try {
                IP::parseRange($value);
                $this->fail("'$value' should not be a valid range");
            } catch (\LibreNMS\Exceptions\InvalidIpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testToSnmpIndex(): void
    {
        $this->assertSame('192.168.1.5', IP::parse('192.168.1.5')->toSnmpIndex());
        $this->assertSame('32.1.8.120.224.0.130.226.134.161.0.0.0.0.0.0', IP::parse('2001:878:e000:82e2:86a1:0000:0000:0000')->toSnmpIndex());
        $this->assertSame('0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1', IP::parse('::1')->toSnmpIndex());
        $this->assertSame('32.1.8.120.0.0.224.0.0.130.0.226.0.136.0.161', IP::parse('2001:0878:0000:e000:0082:00e2:0088:00a1')->toSnmpIndex());
    }
}
