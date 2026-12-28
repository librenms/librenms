<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\Vrf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Modules\Ipv6Addresses;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class Ipv6AddressesTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    private Port $port;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'generic']);
        $this->port = Port::factory()->for($this->device)->create(['ifIndex' => 9]);
        Vrf::factory()->for($this->device)->create(['context_name' => 'red', 'context_verified' => true, 'context_enabled' => true]);
    }

    public function testAddressesAreOnlyRemovedWhenEveryContextAnswers(): void
    {
        $address = fn (string $hex): array => [
            "IP-MIB::ipAddressIfIndex[ipv6][\"$hex\"]" => '9',
            "IP-MIB::ipAddressPrefix[ipv6][\"$hex\"]" => "IP-MIB::ipAddressPrefixOrigin[9][ipv6][\"$hex\"][64]",
        ];
        $default = $address('20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01');
        $red = $address('20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01');

        $this->discover(['' => $default, 'red' => $red]);
        $this->assertSame(['2001:db8::1' => '', '2001:db8:1::1' => 'red'], $this->addresses());

        $this->discover(['' => $default, 'red' => null]);
        $this->assertSame(['2001:db8::1' => '', '2001:db8:1::1' => 'red'], $this->addresses());

        $this->discover(['' => $default, 'red' => []]);
        $this->assertSame(['2001:db8::1' => ''], $this->addresses());
    }

    #[DataProvider('legacyAddressIndexes')]
    public function testDiscoversLegacyIpv6Address(string $numericIndex, string $formattedIndex, ?string $expected): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(
            fn (string $target, string $oid, mixed $config, SnmpQueryOptions $options): SnmpResponse => new SnmpResponse(str_starts_with($oid, 'IP-MIB::') ? [] : [
                $oid . ($options->numericIndexes ? $numericIndex : $formattedIndex) => $oid === 'IPV6-MIB::ipv6AddrPfxLength' ? '64' : 'stateful',
            ])
        );

        $addresses = $this->makeOs($backend)->discoverIpv6Addresses();

        if ($expected === null) {
            $this->assertCount(0, $addresses);

            return;
        }

        $this->assertCount(1, $addresses);
        $address = $addresses->first();
        $this->assertSame($expected, $address->ipv6_compressed);
        $this->assertSame($this->port->port_id, $address->port_id);
        $this->assertSame('64', (string) $address->ipv6_prefixlen);
        $this->assertSame('manual', $address->ipv6_origin);
        $this->assertSame('', $address->context_name);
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

    /**
     * @param  array<string, array<string, string>|null>  $contexts  ipAddressTable of each context, null for no answer
     */
    private function discover(array $contexts): void
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid, mixed $config, SnmpQueryOptions $options): SnmpResponse => $contexts[$options->context] === null
            ? new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.9:161', 1)
            : new SnmpResponse($oid === 'IP-MIB::ipAddressTable' ? $contexts[$options->context] : []));

        (new Ipv6Addresses)->discover($this->makeOs($backend));
    }

    private function makeOs(SnmpBackendInterface $backend): OS
    {
        $this->app->instance(SnmpBackendInterface::class, $backend);
        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    /**
     * @return array<string, string> context by address
     */
    private function addresses(): array
    {
        return $this->device->ipv6()->orderBy('ipv6_address')->pluck('context_name', 'ipv6_compressed')->all();
    }
}
