<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Modules\Ipv4Addresses;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class GaiaIpv4AddressesTest extends DBTestCase
{
    use DatabaseTransactions;

    private const array ANSWERS = [
        'IP-MIB::ipAdEntAddr' => ['IP-MIB::ipAdEntAddr.192.168.196.1' => '192.168.196.1'],
        'IP-MIB::ipAdEntIfIndex' => ['IP-MIB::ipAdEntIfIndex.192.168.196.1' => '53'],
        'IP-MIB::ipAdEntNetMask' => ['IP-MIB::ipAdEntNetMask.192.168.196.1' => '255.255.255.240'],
        'CHECKPOINT-MIB::svnNetIfVsid' => ['CHECKPOINT-MIB::svnNetIfVsid.1.0' => '1'],
        'CHECKPOINT-MIB::haClusterIpTable' => [
            'CHECKPOINT-MIB::haClusterIpIfName.2.0' => 'bond1.10',
            'CHECKPOINT-MIB::haClusterIpAddr.2.0' => '192.0.2.221',
            'CHECKPOINT-MIB::haClusterIpNetMask.2.0' => '255.255.255.252',
        ],
    ];

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'gaia']);
        Port::factory()->for($this->device)->create(['ifIndex' => 53, 'ifName' => 'bond1.10']);
    }

    public function testClusterMemberKeepsItsOwnAddress(): void
    {
        $this->discover(['CHECKPOINT-MIB::svnNetIfVsid' => ['CHECKPOINT-MIB::svnNetIfVsid.1.0' => '0']]);

        $this->assertSame(['192.168.196.1/28'], $this->addresses());
    }

    #[DataProvider('clusterWalks')]
    public function testClusterAddressIsKeptWhenAWalkTimesOut(string $oid): void
    {
        $this->discover();
        $this->discover([$oid => null]);

        $this->assertSame(['192.0.2.221/30'], $this->addresses());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clusterWalks(): array
    {
        return [
            'VSID walk' => ['CHECKPOINT-MIB::svnNetIfVsid'],
            'cluster IP walk' => ['CHECKPOINT-MIB::haClusterIpTable'],
        ];
    }

    /**
     * @param  array<string, array<string, string>|null>  $answers  null for no answer
     */
    private function discover(array $answers = []): void
    {
        $answers += self::ANSWERS;
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => $answers[$oid] === null
            ? new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.9:161', 1)
            : new SnmpResponse($answers[$oid]));
        $this->app->instance(SnmpBackendInterface::class, $backend);

        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();
        (new Ipv4Addresses)->discover(OS::make($deviceArray));
    }

    /**
     * @return string[]
     */
    private function addresses(): array
    {
        return $this->device->ipv4()->get()->map(fn ($ip): string => "$ip->ipv4_address/$ip->ipv4_prefixlen")->all();
    }
}
