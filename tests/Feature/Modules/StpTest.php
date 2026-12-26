<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use App\Models\PortStp;
use App\Models\Stp as StpInstance;
use App\Models\Vlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Stp;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\DBTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class StpTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'generic']);
        DevicePollingMethod::factory()->for($this->device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($this->device->device_id);
    }

    #[DataProvider('discoveryQueries')]
    public function testDiscoveryTimeoutKeepsInstancesAndPorts(string $silentOid): void
    {
        $this->createInstance(null);
        $port = Port::factory()->for($this->device)->create(['ifIndex' => 1]);
        PortStp::factory()->for($this->device)->create(['port_id' => $port->port_id, 'port_index' => 1]);
        $answer = fn (string $target, array|string $oids): SnmpResponse => in_array($silentOid, (array) $oids, true) ? $this->timeout() : new SnmpResponse([
            'BRIDGE-MIB::dot1dStpProtocolSpecification.0' => '3',
            'BRIDGE-MIB::dot1dBaseBridgeAddress.0' => '00:11:22:33:44:55',
        ]);
        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('get')->willReturnCallback($answer);
        $backend->method('walk')->willReturnCallback($answer);
        $this->app->instance(SnmpBackendInterface::class, $backend);

        new Stp()->discover($this->os());

        $this->assertSame(1, $this->device->stpInstances()->count());
        $this->assertSame(1, $this->device->stpPorts()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function discoveryQueries(): array
    {
        return [
            'protocol' => ['BRIDGE-MIB::dot1dStpProtocolSpecification.0'],
            'instance' => ['BRIDGE-MIB::dot1dBaseBridgeAddress.0'],
            'bridge ports' => ['BRIDGE-MIB::dot1dBasePortIfIndex'],
            'port table' => ['BRIDGE-MIB::dot1dStpPortTable'],
        ];
    }

    public function testCiscoDiscoveryTimeoutKeepsVlanInstances(): void
    {
        $this->device->update(['os' => 'ios']);
        Vlan::factory()->for($this->device)->create(['vlan_vlan' => 10]);
        $this->createInstance(10);
        $this->fakeSnmp(['' => $this->timeout(), '10' => $this->timeout()]);

        new Stp()->discover($this->os());

        $this->assertSame(1, $this->device->stpInstances()->count());
    }

    public function testCiscoVlanWithoutAnswerDoesNotStopOtherVlans(): void
    {
        $this->device->update(['os' => 'ios']);
        Vlan::factory()->for($this->device)->create(['vlan_vlan' => 10]);
        Vlan::factory()->for($this->device)->create(['vlan_vlan' => 20]);
        $this->fakeSnmp([
            '' => new SnmpResponse([]),
            '10' => $this->timeout(),
            '20' => new SnmpResponse(['BRIDGE-MIB::dot1dStpProtocolSpecification.0' => '3']),
        ]);

        new Stp()->discover($this->os());

        $this->assertEquals([20], $this->device->stpInstances()->pluck('vlan')->all());
    }

    public function testDiscoveryRemovesInstancesWhenStpIsGone(): void
    {
        $this->createInstance(null);
        $this->fakeSnmp(['' => new SnmpResponse([])]);

        new Stp()->discover($this->os());

        $this->assertSame(0, $this->device->stpInstances()->count());
    }

    public function testPollTimeoutKeepsOnlyTheAffectedInstance(): void
    {
        $silent = $this->createInstance(10);
        $answering = $this->createInstance(20);
        $this->fakeSnmp([
            '10' => $this->timeout(),
            '20' => new SnmpResponse([
                'BRIDGE-MIB::dot1dStpTimeSinceTopologyChange.0' => '6000',
                'BRIDGE-MIB::dot1dStpTopChanges.0' => '5',
                'BRIDGE-MIB::dot1dStpDesignatedRoot.0' => '80 00 AA BB CC DD EE FF',
            ]),
        ]);

        new Stp()->poll($this->os(), $this->createStub(DataStorageInterface::class));

        $silent->refresh();
        $this->assertSame('001122334455', $silent->designatedRoot);
        $this->assertEquals(1, $silent->rootBridge);
        $this->assertEquals(300, $silent->timeSinceTopologyChange);

        $answering->refresh();
        $this->assertSame('aabbccddeeff', $answering->designatedRoot);
        $this->assertEquals(0, $answering->rootBridge);
        $this->assertEquals(60, $answering->timeSinceTopologyChange);
    }

    private function os(): OS
    {
        $device = $this->device->toArray();

        return OS::make($device);
    }

    private function createInstance(?int $vlan): StpInstance
    {
        return StpInstance::factory()->for($this->device)->create([
            'vlan' => $vlan,
            'rootBridge' => 1,
            'bridgeAddress' => '001122334455',
            'designatedRoot' => '001122334455',
            'timeSinceTopologyChange' => 300,
            'topChanges' => 1,
        ]);
    }

    private function timeout(): SnmpResponse
    {
        return new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161.', 1);
    }

    /**
     * @param  array<int|string, SnmpResponse>  $responses  keyed by context
     */
    private function fakeSnmp(array $responses): void
    {
        $answer = fn (string $target, array|string $oids, SnmpConfig $config, SnmpQueryOptions $options): SnmpResponse => $responses[$options->context];
        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('get')->willReturnCallback($answer);
        $backend->method('walk')->willReturnCallback($answer);
        $this->app->instance(SnmpBackendInterface::class, $backend);
    }
}
