<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Ospf;
use LibreNMS\OS;
use LibreNMS\OS\NokiaIsam;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class OspfTest extends InMemoryDbTestCase
{
    private const array IHUB = [
        'IP-MIB::ipAdEntIfIndex' => ['IP-MIB::ipAdEntIfIndex.192.0.2.1' => '1'],
        'OSPF-MIB::ospfGeneralGroup' => [
            'OSPF-MIB::ospfRouterId.0' => '192.0.2.1',
            'OSPF-MIB::ospfAdminStat.0' => 'enabled',
            'OSPF-MIB::ospfVersionNumber.0' => 'version2',
            'OSPF-MIB::ospfAreaBdrRtrStatus.0' => 'false',
            'OSPF-MIB::ospfASBdrRtrStatus.0' => 'false',
            'OSPF-MIB::ospfExternLsaCount.0' => '0',
            'OSPF-MIB::ospfExternLsaCksumSum.0' => '0',
            'OSPF-MIB::ospfTOSSupport.0' => 'false',
            'OSPF-MIB::ospfOriginateNewLsas.0' => '1',
            'OSPF-MIB::ospfRxNewLsas.0' => '1',
        ],
    ];

    public function testNokiaIsamKeepsOspfWhenTheIhubStopsAnswering(): void
    {
        $os = $this->isam();
        $this->discoverAndPoll($os, self::IHUB, self::IHUB);
        $this->assertSame(['192.0.2.1'], $os->getDevice()->ospfInstances()->pluck('ospfRouterId')->all());

        $timeout = 'Timeout: No Response from udp:127.0.0.1:161';
        $this->discoverAndPoll($os, $timeout, $timeout);
        $this->assertSame(['192.0.2.1'], $os->getDevice()->ospfInstances()->pluck('ospfRouterId')->all());
    }

    #[DataProvider('missingIhub')]
    public function testNokiaIsamWithoutIhubIsNotAskedForItWhenPolling(string $error): void
    {
        $os = $this->isam();

        $this->discoverAndPoll($os, $error, self::IHUB);

        $this->assertSame(0, $os->getDevice()->ospfInstances()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingIhub(): array
    {
        return [
            'SNMPv2c times out' => ['Timeout: No Response from udp:127.0.0.1:161'],
            'SNMPv3 rejects the context' => ['Bad context specified'],
        ];
    }

    private function isam(): NokiaIsam
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();
        $os = OS::make($deviceArray);
        $this->assertInstanceOf(NokiaIsam::class, $os);

        return $os;
    }

    /**
     * The answers of the ihub by walked OID or the error it fails with, the default context has no data.
     *
     * @param  array<string, array<string, string>>|string  $discovery
     * @param  array<string, array<string, string>>|string  $polling
     */
    private function discoverAndPoll(NokiaIsam $os, array|string $discovery, array|string $polling): void
    {
        $ihub = $discovery;
        $this->mock(SnmpBackendInterface::class)->allows('walk')->andReturnUsing(function (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options) use (&$ihub): SnmpResponse {
            if ($options->context !== 'ihub') {
                return new SnmpResponse([]);
            }

            return is_string($ihub) ? new SnmpResponse([], $ihub, 1) : new SnmpResponse($ihub[$oid] ?? []);
        });

        $os->discoverIpv4Addresses();
        $ihub = $polling;
        (new Ospf)->poll($os, Mockery::spy(DataStorageInterface::class));
    }
}
