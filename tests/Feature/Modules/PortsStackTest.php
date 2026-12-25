<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\PortStack;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\PortsStack;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class PortsStackTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'nxos']);
        foreach ([1 => 'Eth1/1', 2 => 'Eth1/2', 10 => 'Vlan10', 100 => 'Po100'] as $ifIndex => $name) {
            Port::factory()->for($this->device)->create([
                'ifIndex' => $ifIndex, 'ifName' => $name, 'ifDescr' => $name, 'ifType' => $ifIndex === 100 ? 'ieee8023adLag' : 'propVirtual',
            ]);
        }
    }

    public function testDroppedLagMemberIsKeptUntilItRejoins(): void
    {
        $this->discover([1, 2]);
        $this->poll([1]);
        $this->poll([1]);
        $this->assertSame([1 => 'active', 2 => 'notInService'], $this->members());

        $this->poll([1, 2]);
        $this->assertSame([1 => 'active', 2 => 'active'], $this->members());
        $this->assertSame(['LAG member Eth1/2 dropped out of Po100', 'LAG member Eth1/2 rejoined Po100'], $this->events());
    }

    public function testDroppedLagMemberIsRemovedByTheNextDiscovery(): void
    {
        $this->discover([1, 2]);
        $this->discover([1]);
        $this->assertSame([1 => 'active', 2 => 'notInService'], $this->members());

        $this->discover([1]);
        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame(['LAG member Eth1/2 dropped out of Po100', 'LAG member Eth1/2 was removed from Po100'], $this->events());
    }

    public function testEveryMemberDropped(): void
    {
        $this->discover([1, 2]);
        PortStack::factory()->for($this->device)->create(['high_ifIndex' => 1, 'high_port_id' => PortCache::getIdFromIfIndex(1), 'low_ifIndex' => 10, 'low_port_id' => PortCache::getIdFromIfIndex(10), 'ifStackStatus' => 'active']);

        $this->poll([]);
        $this->assertSame([1 => 'notInService', 2 => 'notInService'], $this->members());

        $this->discover([]);
        $this->assertSame([], $this->members());
        $this->assertSame('active', $this->device->portsStack()->sole()->ifStackStatus);
    }

    public function testFailedWalkKeepsTheMembers(): void
    {
        $this->discover([1, 2]);
        $this->poll([1], new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));

        $this->assertSame([1 => 'active', 2 => 'active'], $this->members());
        $this->assertSame([], $this->events());
    }

    /**
     * @param  int[]  $members
     */
    private function discover(array $members): void
    {
        (new PortsStack)->discover($this->os($members));
    }

    /**
     * @param  int[]  $members
     */
    private function poll(array $members, ?SnmpResponse $lagResponse = null): void
    {
        (new PortsStack)->poll($this->os($members, $lagResponse), Mockery::mock(DataStorageInterface::class));
    }

    /**
     * @param  int[]  $members  ifIndexes in the bundle, the device has no ifStackTable
     */
    private function os(array $members, ?SnmpResponse $lagResponse = null): OS
    {
        $rows = [];
        foreach ($members as $ifIndex) {
            $rows["IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[$ifIndex]"] = '100';
        }
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => str_starts_with($oid, 'IEEE8023-LAG-MIB::') ? $lagResponse ?? new SnmpResponse($rows) : new SnmpResponse);
        $this->app->instance(SnmpBackendInterface::class, $backend);

        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    /**
     * @return array<int, string> status by member ifIndex
     */
    private function members(): array
    {
        return $this->device->portsStack()->where('low_ifIndex', 100)->orderBy('high_ifIndex')->pluck('ifStackStatus', 'high_ifIndex')->all();
    }

    /**
     * @return string[]
     */
    private function events(): array
    {
        return Eventlog::where('device_id', $this->device->device_id)->where('type', 'interface')->orderBy('event_id')->pluck('message')->all();
    }
}
