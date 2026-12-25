<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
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
        foreach ([1 => 'Eth1/1', 2 => 'Eth1/2', 100 => 'Po100'] as $ifIndex => $name) {
            Port::factory()->for($this->device)->create(['ifIndex' => $ifIndex, 'ifName' => $name, 'ifDescr' => $name]);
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

    public function testDroppedLagMemberIsRemovedByDiscovery(): void
    {
        $this->discover([1, 2]);
        $this->poll([1]);
        $this->discover([1]);

        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame(['LAG member Eth1/2 dropped out of Po100', 'LAG member Eth1/2 was removed from Po100'], $this->events());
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
    private function poll(array $members): void
    {
        (new PortsStack)->poll($this->os($members), Mockery::mock(DataStorageInterface::class));
    }

    /**
     * @param  int[]  $members  ifIndexes in the bundle, the device has no ifStackTable
     */
    private function os(array $members): OS
    {
        $rows = [];
        foreach ($members as $ifIndex) {
            $rows["IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[$ifIndex]"] = '100';
        }
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => new SnmpResponse(str_starts_with($oid, 'IEEE8023-LAG-MIB::') ? $rows : []));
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
