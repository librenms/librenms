<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\PortCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Database\Eloquent\Collection;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class Ipv6AddressesTest extends TestCase
{
    #[DataProvider('legacyAddressIndexes')]
    public function testDiscoversLegacyIpv6Address(string $numericIndex, string $formattedIndex, ?string $expected): void
    {
        $device = new Device(['hostname' => '192.0.2.1']);
        $device->device_id = 1;
        $device->setRelation('attribs', new Collection);
        $device->setRelation('vrfs', new Collection);

        $secret = new Secret([
            'secret_type' => SecretType::SnmpCommunity,
            'data' => ['community' => 'test-community'],
        ]);
        $method = new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp,
            'enabled' => true,
            'affects_availability' => true,
        ]);
        $method->setRelation('device', $device);
        $method->setRelation('secret', $secret);
        $device->setRelation('pollingMethods', collect([$method]));

        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(
            fn (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options): SnmpResponse => new SnmpResponse(str_starts_with($oid, 'IP-MIB::') ? [] : [
                $oid . ($options->numericIndexes ? $numericIndex : $formattedIndex) => $oid === 'IPV6-MIB::ipv6AddrPfxLength' ? '64' : '1',
            ])
        );

        $this->app->instance(SnmpQueryBuilder::class, new SnmpQueryBuilder($backend)->device($device));
        PortCache::shouldReceive('getIdFromIfIndex')->with('9', $device)->andReturn(71);

        DeviceCache::fake($device);
        $deviceArray = ['device_id' => 1, 'os' => 'generic'];
        $addresses = OS::make($deviceArray)->discoverIpv6Addresses();

        if ($expected === null) {
            $this->assertCount(0, $addresses);

            return;
        }

        $this->assertCount(1, $addresses);
        $address = $addresses->first();
        $this->assertSame($expected, $address->ipv6_compressed);
        $this->assertSame(71, $address->port_id);
        $this->assertSame('64', (string) $address->ipv6_prefixlen);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function legacyAddressIndexes(): array
    {
        $asciiIndex = static function (string $address, ?string $expected): array {
            $octets = array_map(ord(...), str_split($address));

            return [
                '.9.' . implode('.', $octets),
                '[9][' . implode(':', str_split(bin2hex(substr($address, 0, 16)), 4)) . '].' . implode('.', array_slice($octets, 16)),
                $expected,
            ];
        };

        return [
            'fixed-length index' => [
                '.9.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.1',
                '[9][2001:db8:0:0:0:0:0:1]',
                '2001:db8::1',
            ],
            'fixed-length index starting with 16' => [
                '.9.16.253.0.0.0.0.0.0.0.0.0.0.0.0.0.42',
                '[9][10fd:0:0:0:0:0:0:2a]',
                '10fd::2a',
            ],
            'length-prefixed global address' => [
                '.9.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.42',
                '[9][1020:10d:b800:0:0:0:0:0].42',
                '2001:db8::2a',
            ],
            'length-prefixed ULA' => [
                '.9.16.253.66.18.52.86.120.154.188.18.52.86.120.154.188.222.240',
                '[9][10fd:4212:3456:789a:bc12:3456:789a:bcde].240',
                'fd42:1234:5678:9abc:1234:5678:9abc:def0',
            ],
            'length-prefixed link-local' => [
                '.9.16.254.128.0.0.0.0.0.0.18.52.86.120.154.188.222.240',
                '[9][10fe:8000:0:0:12:3456:789a:bcde].240',
                'fe80::1234:5678:9abc:def0',
            ],
            'length-prefixed loopback' => [
                '.9.16.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.1',
                '[9][1000:0:0:0:0:0:0:0].1',
                '::1',
            ],
            'ASCII CIDR index FS S3900-24F4S' => $asciiIndex('2a00:e60:afff:2738::2c85:1/64', '2a00:e60:afff:2738::2c85:1'),
            'ASCII CIDR index FS S3900-24T4S' => $asciiIndex('2a00:e60:afff:2741::2c8f:1/64', '2a00:e60:afff:2741::2c8f:1'),
            'ASCII index without prefix' => $asciiIndex('2a00:e60:afff:2738::2c85:1', null),
            'ASCII index with invalid prefix' => $asciiIndex('2a00:e60:afff:2738::2c85:1/129', null),
            'ASCII index with mismatched prefix' => $asciiIndex('2a00:e60:afff:2738::2c85:1/48', null),
            'ASCII index with invalid IPv6 address' => $asciiIndex('2a00:e60:afff:2738:::2c85:1/64', null),
            'ASCII index with extra characters' => $asciiIndex('2a00:e60:afff:2738::2c85:1/64 ', null),
            'short index' => [
                '.9.32.1.13.184.0.0.0.0.0.0.0.0.0.0.1',
                '[9]',
                null,
            ],
            'invalid length subidentifier' => [
                '.9.15.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.42',
                '[9][f20:10d:b800:0:0:0:0:0].42',
                null,
            ],
            'out-of-range octet' => [
                '.9.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.256',
                '[9]',
                null,
            ],
        ];
    }
}
