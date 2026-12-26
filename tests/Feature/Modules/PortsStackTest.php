<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Alerting\QueryBuilderParser;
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

        $this->device = Device::factory()->create(['os' => 'nxos', 'status' => 1, 'disabled' => 0, 'ignore' => 0]);
        foreach ([1 => 'Eth1/1', 2 => 'Eth1/2', 10 => 'Vlan10', 100 => 'Po100'] as $ifIndex => $name) {
            // some NX-OS versions report a port-channel as propVirtual, like a VLAN
            Port::factory()->for($this->device)->create(['ifIndex' => $ifIndex, 'ifName' => $name, 'ifDescr' => $name, 'ifType' => $ifIndex < 10 ? 'ethernetCsmacd' : 'propVirtual']);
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
        $this->poll([]);
        $this->assertSame([1 => 'notInService', 2 => 'notInService'], $this->members());
        $this->assertSame(['LAG member Eth1/1 dropped out of Po100', 'LAG member Eth1/2 dropped out of Po100'], $this->events());

        $this->discover([]);
        $this->assertSame([], $this->members());
    }

    public function testPortThatSelectsItselfIsNotALagMember(): void
    {
        $this->discover([1, 2]);
        $this->poll([], lagTable: new SnmpResponse([
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[1]' => '100',
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[2]' => '2',
        ]));

        $this->assertSame([1 => 'active', 2 => 'notInService'], $this->members());
        $this->assertSame(2, $this->device->portsStack()->count());
    }

    public function testIfStackTableRowsAreNotLagMembers(): void
    {
        $ifStackTable = new SnmpResponse(['IF-MIB::ifStackStatus[10][1]' => 'active']);
        $vlanRows = fn (): array => $this->device->portsStack()->where('low_ifIndex', 10)->pluck('ifStackStatus')->all();

        $this->discover([], $ifStackTable);
        $this->poll([]);
        $this->assertSame(['active'], $vlanRows());

        $this->poll([1]);
        $this->assertSame([], $vlanRows());
        $this->assertSame([1 => 'active'], $this->members());

        $this->discover([], $ifStackTable);
        $this->poll([]);
        $this->assertSame(['active'], $vlanRows());
        $this->assertSame([], $this->events());
    }

    public function testAlertRuleOnlyMatchesDroppedLagMembers(): void
    {
        $this->discover([], new SnmpResponse(['IF-MIB::ifStackStatus[10][1]' => 'notInService']));
        $this->assertSame([], $this->alertingPorts());

        $this->discover([1, 2]);
        $this->assertSame([], $this->alertingPorts());

        $this->poll([1]);
        $this->assertSame(['Eth1/2'], $this->alertingPorts());
    }

    public function testFailedWalkKeepsTheMembers(): void
    {
        $this->discover([1, 2]);
        $this->poll([1], lagTable: new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));

        $this->assertSame([1 => 'active', 2 => 'active'], $this->members());
        $this->assertSame([], $this->events());
    }

    /**
     * @param  int[]  $members
     */
    private function discover(array $members, ?SnmpResponse $ifStackTable = null): void
    {
        (new PortsStack)->discover($this->os($members, $ifStackTable));
    }

    /**
     * @param  int[]  $members
     */
    private function poll(array $members, ?SnmpResponse $lagTable = null): void
    {
        (new PortsStack)->poll($this->os($members, lagTable: $lagTable), Mockery::mock(DataStorageInterface::class));
    }

    /**
     * @param  int[]  $members  ifIndexes in the bundle
     */
    private function os(array $members, ?SnmpResponse $ifStackTable = null, ?SnmpResponse $lagTable = null): OS
    {
        $rows = [];
        foreach ($members as $ifIndex) {
            $rows["IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[$ifIndex]"] = '100';
        }
        $ifStackTable ??= new SnmpResponse;
        $lagTable ??= new SnmpResponse($rows);
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => $oid === 'IF-MIB::ifStackStatus' ? $ifStackTable : $lagTable);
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

    /**
     * @return string[] names of the ports matched by the rule in the collection
     */
    private function alertingPorts(): array
    {
        $rules = json_decode((string) file_get_contents(resource_path('definitions/alert_rules.json')), true);
        $rule = array_column($rules, 'builder', 'name')['LAG member dropped from bundle'];

        return array_column(DB::select(QueryBuilderParser::fromJson($rule)->toSql(), [$this->device->device_id]), 'ifName');
    }
}
