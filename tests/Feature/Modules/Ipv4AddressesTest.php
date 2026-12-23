<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Port;
use App\Models\Vrf;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\NetSnmp;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Modules\Ipv4Addresses;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Util\Binaries;
use Mockery;

final class Ipv4AddressesTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string TIMEOUT = 'Timeout: No Response from udp:192.0.2.9:161';

    private const array WALKS = [
        'IP-MIB::ipAdEntAddr' => 'ipAdEntAddr.192.0.2.1 = 192.0.2.1',
        'IP-MIB::ipAdEntIfIndex' => 'ipAdEntIfIndex.192.0.2.1 = 3',
        'IP-MIB::ipAdEntNetMask' => 'ipAdEntNetMask.192.0.2.1 = 255.255.255.0',
    ];

    private const array CHANGED_WALKS = [
        'IP-MIB::ipAdEntAddr' => 'ipAdEntAddr.192.0.2.2 = 192.0.2.2',
        'IP-MIB::ipAdEntIfIndex' => 'ipAdEntIfIndex.192.0.2.2 = 3',
        'IP-MIB::ipAdEntNetMask' => 'ipAdEntNetMask.192.0.2.2 = 255.255.255.0',
    ];

    private const array VRF_WALKS = [
        'IP-MIB::ipAdEntAddr' => 'ipAdEntAddr.198.51.100.1 = 198.51.100.1',
        'IP-MIB::ipAdEntIfIndex' => 'ipAdEntIfIndex.198.51.100.1 = 4',
        'IP-MIB::ipAdEntNetMask' => 'ipAdEntNetMask.198.51.100.1 = 255.255.255.0',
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

        $this->assertSame(['192.0.2.1/24'], $this->addresses());
    }

    public function testAddressesAreKeptWhenTheDeviceDoesNotAnswer(): void
    {
        $this->discover();
        $this->discover(['' => null]);

        $this->assertSame(['192.0.2.1/24'], $this->addresses());
    }

    public function testAddressesAreRemovedWhenTheDeviceListsNone(): void
    {
        $this->discover();
        $this->discover(['' => []]);

        $this->assertSame([], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerKeepsItsAddresses(): void
    {
        $this->createVrf();

        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS]);
        $this->discover(['' => self::CHANGED_WALKS, 'red' => null]);

        $this->assertSame(['192.0.2.2/24', '198.51.100.1/24 red'], $this->addresses());
    }

    public function testVrfContextWhoseWalkExceedsTheExecTimeoutKeepsItsAddresses(): void
    {
        $this->createVrf();
        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS]);

        $snmpwalk = $this->fakeSnmpwalk(self::CHANGED_WALKS);
        try {
            config(['librenms.binaries.snmpwalk' => $snmpwalk, 'librenms.binaries.snmpbulkwalk' => $snmpwalk]);
            LibrenmsConfig::set('snmp.exec_timeout', 1);
            (new Ipv4Addresses)->discover($this->makeOs(new NetSnmp(binaries: new Binaries)));
        } finally {
            unlink($snmpwalk);
        }

        $this->assertSame(['192.0.2.2/24', '198.51.100.1/24 red'], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerDoesNotCopyTheAddressesOfAContextThatDiffersInCase(): void
    {
        $this->createVrf();
        $upperCase = $this->createVrf('RED');

        $this->discover(['' => self::WALKS, 'red' => self::VRF_WALKS, 'RED' => self::VRF_WALKS]);
        $upperCase->update(['context_enabled' => false]);
        $this->discover(['' => self::WALKS, 'red' => null]);

        $this->assertEqualsCanonicalizing(['192.0.2.1/24', '198.51.100.1/24 RED', '198.51.100.1/24 red'], $this->addresses());
    }

    public function testVrfContextThatDoesNotAnswerDoesNotCopyAddressesSavedAfterTheDeviceWasLoaded(): void
    {
        $this->createVrf();
        $os = $this->makeOs($this->backend(['' => self::WALKS, 'red' => null]));
        $os->getDevice()->load('ipv4');

        $this->discover(['' => [], 'red' => self::VRF_WALKS]);
        DeviceCache::fake($os->getDevice());
        $this->app->instance(SnmpBackendInterface::class, $this->backend(['' => self::WALKS, 'red' => null]));
        (new Ipv4Addresses)->discover($os);

        $this->assertSame(['192.0.2.1/24', '198.51.100.1/24 red'], $this->addresses());
    }

    public function testNokiaIsamVrfContextThatDoesNotAnswerKeepsItsAddresses(): void
    {
        $this->device->update(['os' => 'nokia-isam']);
        $this->createVrf();

        $this->discover(['' => [], 'ihub' => self::WALKS, 'red' => self::VRF_WALKS]);
        $this->assertSame(['192.0.2.1/24', '198.51.100.1/24 red'], $this->addresses());

        $this->discover(['' => [], 'ihub' => self::CHANGED_WALKS, 'red' => null]);

        $this->assertSame(['192.0.2.2/24', '198.51.100.1/24 red'], $this->addresses());
    }

    public function testNokiaIsamStoresTheAddressesOfAnIhubVrfOnceInTheDefaultContext(): void
    {
        $this->device->update(['os' => 'nokia-isam']);
        $this->createVrf('ihub');

        $this->discover(['' => [], 'ihub' => self::WALKS]);

        $this->assertSame(['192.0.2.1/24'], $this->addresses());
    }

    public function testNokiaIsamWithoutIhubContextKeepsItsOtherAddresses(): void
    {
        $this->device->update(['os' => 'nokia-isam']);

        $this->discover(['' => self::WALKS, 'ihub' => null]);

        $this->assertSame(['192.0.2.1/24'], $this->addresses());
    }

    /**
     * @param  array<string, array<string, string>|null>  $contexts  walk output by context, null when the context does not answer
     */
    private function discover(array $contexts = ['' => self::WALKS]): void
    {
        (new Ipv4Addresses)->discover($this->makeOs($this->backend($contexts)));
    }

    /**
     * @param  array<string, array<string, string>|null>  $contexts  walk output by context, null when the context does not answer
     */
    private function backend(array $contexts): SnmpBackendInterface
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid, mixed $config, SnmpQueryOptions $options) use ($contexts): RawSnmpResponse {
            if (array_key_exists($options->context, $contexts) && $contexts[$options->context] === null) {
                return new RawSnmpResponse('', self::TIMEOUT, 1);
            }

            return new RawSnmpResponse($contexts[$options->context][$oid] ?? '');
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

    private function createVrf(string $context = 'red'): Vrf
    {
        Port::factory()->for($this->device)->create(['ifIndex' => 4]);

        return Vrf::factory()->for($this->device)->create(['vrf_name' => $context, 'context_name' => $context, 'context_verified' => true, 'context_enabled' => true]);
    }

    /**
     * A snmpwalk that prints the walks, but hangs in the red context
     *
     * @param  array<string, string>  $walks
     */
    private function fakeSnmpwalk(array $walks): string
    {
        $script = "#!/bin/sh\ncase \"\$*\" in\n*@red*) exec sleep 10 ;;\n";
        foreach ($walks as $oid => $output) {
            $script .= "*$oid*) echo '$output' ;;\n";
        }

        $file = tempnam(sys_get_temp_dir(), 'snmpwalk');
        file_put_contents($file, $script . "esac\n");
        chmod($file, 0755);

        return $file;
    }

    /**
     * @return string[]
     */
    private function addresses(): array
    {
        return $this->device->ipv4()->orderBy('ipv4_address')->get()
            ->map(fn ($ip): string => trim("$ip->ipv4_address/$ip->ipv4_prefixlen $ip->context_name"))->all();
    }
}
