<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use App\Models\Vrf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LogicException;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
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

    private const string TIMEOUT = 'Timeout: No Response from udp:192.0.2.9:161';

    private const array WALKS = [
        'IP-MIB::ipAddressTable' => <<<'SNMP'
            IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01"] = 3
            IP-MIB::ipAddressPrefix[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01"] = IP-MIB::ipAddressPrefixOrigin[3][ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:00"][64]
            IP-MIB::ipAddressOrigin[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01"] = manual
            SNMP,
    ];

    private const array CHANGED_WALKS = [
        'IP-MIB::ipAddressTable' => <<<'SNMP'
            IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:02"] = 3
            IP-MIB::ipAddressPrefix[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:02"] = IP-MIB::ipAddressPrefixOrigin[3][ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:00"][64]
            IP-MIB::ipAddressOrigin[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:02"] = manual
            SNMP,
    ];

    private const array VRF_WALKS = [
        'IP-MIB::ipAddressTable' => <<<'SNMP'
            IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01"] = 4
            IP-MIB::ipAddressPrefix[ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01"] = IP-MIB::ipAddressPrefixOrigin[4][ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:00"][64]
            IP-MIB::ipAddressOrigin[ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01"] = manual
            SNMP,
    ];

    private const array NO_PREFIX_POINTER_WALKS = [
        'IP-MIB::ipAddressTable' => <<<'SNMP'
            IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01"] = 3
            IP-MIB::ipAddressOrigin[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:01"] = manual
            SNMP,
        'IP-MIB::ipAddressPrefixOrigin' => null,
    ];

    private const array VRF_NO_PREFIX_POINTER_WALKS = [
        'IP-MIB::ipAddressTable' => <<<'SNMP'
            IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01"] = 4
            IP-MIB::ipAddressOrigin[ipv6]["20:01:0d:b8:00:01:00:00:00:00:00:00:00:00:00:01"] = manual
            SNMP,
        'IP-MIB::ipAddressPrefixOrigin' => null,
    ];

    private const array IPV6_MIB_WALKS = [
        'IPV6-MIB::ipv6AddrPfxLength' => 'IPV6-MIB::ipv6AddrPfxLength.3.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.3 = 64',
        'IPV6-MIB::ipv6AddrType' => 'IPV6-MIB::ipv6AddrType.3.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.3 = stateful',
    ];

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'generic']);
        Port::factory()->for($this->device)->create(['ifIndex' => 3]);
    }

    public function testIpMibAddressesAreDiscovered(): void
    {
        $this->discover();

        $this->assertSame(['2001:db8::1/64'], $this->addresses());
    }

    public function testIpv6MibAddressesAreDiscoveredWhenIpMibListsNone(): void
    {
        $this->discover(['' => self::IPV6_MIB_WALKS]);

        $this->assertSame(['2001:db8::3/64'], $this->addresses());
    }

    public function testIpv6MibAddressTypeSetsTheOrigin(): void
    {
        $this->discover(['' => self::IPV6_MIB_WALKS]);

        $this->assertSame(['manual'], $this->device->ipv6()->pluck('ipv6_origin')->all());
    }

    public function testIpv6MibAddressesAreStoredOnceInTheDefaultContext(): void
    {
        $this->createVrf();

        $this->discover(['' => self::IPV6_MIB_WALKS]);

        $this->assertSame(['2001:db8::3/64'], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerKeepsItsAddressesWhenIpv6MibIsWalked(): void
    {
        $this->createVrf();

        $this->discover(['' => self::IPV6_MIB_WALKS, 'red' => self::VRF_WALKS]);
        $this->discover(['' => self::IPV6_MIB_WALKS, 'red' => null]);

        $this->assertSame(['2001:db8::3/64', '2001:db8:1::1/64 red'], $this->addresses());
    }

    public function testVrfContextWhosePrefixWalkDoesNotAnswerKeepsItsAddresses(): void
    {
        $this->createVrf();

        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS]);
        $this->discover(['' => self::CHANGED_WALKS, 'red' => self::VRF_NO_PREFIX_POINTER_WALKS]);

        $this->assertSame(['2001:db8::2/64', '2001:db8:1::1/64 red'], $this->addresses());
    }

    public function testAddressesAreKeptWhenTheDeviceDoesNotAnswer(): void
    {
        $this->discover();
        $this->discover(['' => null]);

        $this->assertSame(['2001:db8::1/64'], $this->addresses());
    }

    public function testAddressesAreKeptWhenTheIpv6MibWalkDoesNotAnswer(): void
    {
        $this->discover(['' => self::IPV6_MIB_WALKS]);
        $this->discover(['' => ['IPV6-MIB::ipv6AddrPfxLength' => null, 'IPV6-MIB::ipv6AddrType' => null]]);

        $this->assertSame(['2001:db8::3/64'], $this->addresses());
    }

    public function testAddressesAreKeptWhenThePrefixWalkDoesNotAnswer(): void
    {
        $this->discover();
        $this->discover(['' => self::NO_PREFIX_POINTER_WALKS]);

        $this->assertSame(['2001:db8::1/64'], $this->addresses());
    }

    public function testAddressesAreRemovedWhenTheDeviceListsNone(): void
    {
        $this->discover();
        $this->discover(['' => []]);

        $this->assertSame([], $this->addresses());
    }

    /**
     * @param  array<string, string>  $vendorWalks
     */
    #[DataProvider('vendorWalkProvider')]
    public function testAddressesAreKeptWhenTheVendorWalkDoesNotAnswer(string $os, array $vendorWalks): void
    {
        $this->device->update(['os' => $os]);

        $this->discover(['' => $vendorWalks]);
        $this->assertSame(['2001:db8::5/64'], $this->addresses());

        $this->discover(['' => array_map(fn (): null => null, $vendorWalks)]);

        $this->assertSame(['2001:db8::5/64'], $this->addresses());
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function vendorWalkProvider(): array
    {
        return [
            'eltex-mes23xx' => ['eltex-mes23xx', [
                'IP-MIB::ipAddressIfIndex.ipv6' => 'IP-MIB::ipAddressIfIndex[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05"] = 3',
                'RADLAN-IPv6::rlIpAddressTable' => 'RADLAN-IPv6::rlIpAddressPrefixLength[ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05"] = 64',
            ]],
            'eltex-mes24xx' => ['eltex-mes24xx', [
                'IP-MIB::ipAddressPrefixTable' => 'IP-MIB::ipAddressPrefixOrigin[3][ipv6]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05"][64] = manual',
            ]],
            'jetstream' => ['jetstream', [
                'TPLINK-IPV6ADDR-MIB::ipv6ParaConfigAddrTable' => <<<'SNMP'
                    TPLINK-IPV6ADDR-MIB::ipv6ParaConfigAddress[3][unicast][assignedIp]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05"] = 20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05
                    TPLINK-IPV6ADDR-MIB::ipv6ParaConfigPrefixLength[3][unicast][assignedIp]["20:01:0d:b8:00:00:00:00:00:00:00:00:00:00:00:05"] = 64
                    SNMP,
            ]],
        ];
    }

    public function testVrfContextThatDoesNotAnswerKeepsItsAddresses(): void
    {
        $this->createVrf();

        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS]);
        $this->discover(['' => self::CHANGED_WALKS, 'red' => null]);

        $this->assertSame(['2001:db8::2/64', '2001:db8:1::1/64 red'], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerDoesNotCopyTheAddressesOfAContextThatDiffersInCase(): void
    {
        $this->createVrf();
        $upperCase = $this->createVrf('RED');

        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS, 'RED' => self::VRF_WALKS]);
        $upperCase->update(['context_enabled' => false]);
        $this->discover(['' => self::WALKS, 'red' => null]);

        $this->assertEqualsCanonicalizing(['2001:db8::1/64', '2001:db8:1::1/64 RED', '2001:db8:1::1/64 red'], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerDoesNotCopyAddressesSavedAfterTheDeviceWasLoaded(): void
    {
        $this->createVrf();
        $os = $this->makeOs($this->backend(['' => self::WALKS, 'red' => null]));
        $os->getDevice()->load('ipv6');

        $this->discover(['' => [], 'red' => self::VRF_WALKS]);
        DeviceCache::fake($os->getDevice());
        $this->app->instance(SnmpBackendInterface::class, $this->backend(['' => self::WALKS, 'red' => null]));
        (new Ipv6Addresses)->discover($os);

        $this->assertSame(['2001:db8::1/64', '2001:db8:1::1/64 red'], $this->addresses());
    }

    #[DataProvider('legacyAddressIndexes')]
    public function testDiscoversLegacyIpv6Address(string $numericIndex, string $formattedIndex, ?string $expected): void
    {
        $port = Port::factory()->for($this->device)->create(['ifIndex' => 9]);
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(
            fn (string $target, string $oid, mixed $config, SnmpQueryOptions $options): SnmpResponse => new SnmpResponse(str_starts_with($oid, 'IP-MIB::') ? [] : [
                $oid . ($options->numericIndexes ? $numericIndex : $formattedIndex) => $oid === 'IPV6-MIB::ipv6AddrPfxLength' ? '64' : '1',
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
        $this->assertSame($port->port_id, $address->port_id);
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

    private function createVrf(string $context = 'red'): Vrf
    {
        Port::factory()->for($this->device)->create(['ifIndex' => 4]);

        return Vrf::factory()->for($this->device)->create(['vrf_name' => $context, 'context_name' => $context, 'context_verified' => true, 'context_enabled' => true]);
    }

    /**
     * @param  array<string, array<string, string|null>|null>  $contexts  walk output by context and OID, null when it does not answer
     */
    private function discover(array $contexts = ['' => self::WALKS]): void
    {
        (new Ipv6Addresses)->discover($this->makeOs($this->backend($contexts)));
    }

    /**
     * @param  array<string, array<string, string|null>|null>  $contexts  walk output by context and OID, null when it does not answer
     */
    private function backend(array $contexts): SnmpBackendInterface
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid, mixed $config, SnmpQueryOptions $options) use ($contexts): RawSnmpResponse {
            $walks = array_key_exists($options->context, $contexts) ? $contexts[$options->context] : [];
            if ($walks === null || (array_key_exists($oid, $walks) && $walks[$oid] === null)) {
                return new RawSnmpResponse('', self::TIMEOUT, 1);
            }

            $output = $walks[$oid] ?? '';
            if ($output !== '' && $options->numericEnums) {
                throw new LogicException("$oid: this test writes enum values as strings, so the walk must use enumStrings()");
            }

            return new RawSnmpResponse($output);
        });

        return $backend;
    }

    private function makeOs(SnmpBackendInterface $backend): OS
    {
        $this->app->instance(SnmpBackendInterface::class, $backend);

        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    /**
     * @return string[]
     */
    private function addresses(): array
    {
        return $this->device->ipv6()->orderBy('ipv6_address')->get()
            ->map(fn ($ip): string => trim("$ip->ipv6_compressed/$ip->ipv6_prefixlen $ip->context_name"))->all();
    }
}
