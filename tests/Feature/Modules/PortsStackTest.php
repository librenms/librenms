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
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\PortsStack;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

/**
 * Po100 (ifIndex 100) bundles Eth1/1 (ifIndex 1) and Eth1/2 (ifIndex 2).
 * poll([1]) polls while the LAG-MIB only admits to Eth1/1.
 */
final class PortsStackTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'nxos', 'status' => 1, 'disabled' => 0, 'ignore' => 0]);
        foreach ([1 => 'Eth1/1', 2 => 'Eth1/2', 10 => 'Vlan10', 100 => 'Po100', 101 => 'Po101'] as $ifIndex => $name) {
            Port::factory()->for($this->device)->create([
                'ifIndex' => $ifIndex,
                'ifName' => $name,
                'ifDescr' => $name,
                // some NX-OS versions report a port-channel as propVirtual, like a VLAN
                'ifType' => $ifIndex < 10 ? 'ethernetCsmacd' : 'propVirtual',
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
        $this->assertSame([
            'LAG member Eth1/2 dropped out of Po100',
            'LAG member Eth1/2 rejoined Po100',
        ], $this->events());
    }

    public function testDroppedLagMemberIsRemovedByTheNextDiscovery(): void
    {
        $this->discover([1, 2]);
        $this->discover([1]);
        $this->assertSame([1 => 'active', 2 => 'notInService'], $this->members());

        $this->discover([1]);
        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame([
            'LAG member Eth1/2 dropped out of Po100',
            'LAG member Eth1/2 was removed from Po100',
        ], $this->events());
    }

    public function testEveryMemberDropped(): void
    {
        $this->discover([1, 2]);
        $this->poll([]);
        $this->assertSame([1 => 'notInService', 2 => 'notInService'], $this->members());
        $this->assertSame([
            'LAG member Eth1/1 dropped out of Po100',
            'LAG member Eth1/2 dropped out of Po100',
        ], $this->events());

        $this->discover([]);
        $this->assertSame([], $this->members());
    }

    public function testEventsBelongToTheMemberPort(): void
    {
        $this->discover([1, 2]);
        $this->poll([1]);
        $this->poll([1, 2]);
        $this->poll([1]);
        $this->discover([1]);

        $events = Eventlog::where('device_id', $this->device->device_id)->where('type', 'interface')->orderBy('event_id')->get();
        $this->assertSame([Severity::Warning, Severity::Info, Severity::Warning, Severity::Notice], $events->pluck('severity')->all());

        $member = $this->device->ports()->where('ifIndex', 2)->value('port_id');
        $this->assertEquals([$member], $events->pluck('reference')->unique()->all());
    }

    public function testMemberThatMovesToAnotherLagIsRemovedFromTheOldOne(): void
    {
        $moved = new SnmpResponse([
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[1]' => '100',
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[2]' => '101',
        ]);

        $this->discover([1, 2]);
        $this->poll(lagTable: $moved);
        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame([2 => 'active'], $this->members(101));
        $this->assertSame(['LAG member Eth1/2 was removed from Po100'], $this->events());

        $this->poll([1, 2]);
        $this->poll([1]);
        $this->poll(lagTable: $moved);
        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame([2 => 'active'], $this->members(101));
        $this->assertSame([
            'LAG member Eth1/2 was removed from Po100',
            'LAG member Eth1/2 was removed from Po101',
            'LAG member Eth1/2 dropped out of Po100',
            'LAG member Eth1/2 was removed from Po100',
        ], $this->events());
    }

    public function testDeviceThatStartsToAnswerIfStackTable(): void
    {
        $this->discover([1, 2]);
        $this->poll([]);
        $this->poll(ifStackTable: new SnmpResponse(['IF-MIB::ifStackStatus[100][1]' => 'active']));

        $this->assertSame([1 => 'active'], $this->members());
        $this->assertSame([
            'LAG member Eth1/1 dropped out of Po100',
            'LAG member Eth1/2 dropped out of Po100',
            'LAG member Eth1/1 rejoined Po100',
            'LAG member Eth1/2 was removed from Po100',
        ], $this->events());
    }

    public function testPortThatSelectsItselfIsNotALagMember(): void
    {
        $this->discover([1, 2]);
        $this->poll(lagTable: new SnmpResponse([
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[1]' => '100',
            'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[2]' => '2',
        ]));

        $this->assertSame([1 => 'active', 2 => 'notInService'], $this->members());
        $this->assertSame(2, $this->device->portsStack()->count());
    }

    public function testIfStackTableRowsAreNotLagMembers(): void
    {
        $vlanTable = new SnmpResponse(['IF-MIB::ifStackStatus[10][1]' => 'active']);

        $this->discover(ifStackTable: $vlanTable);
        $this->poll([]);
        $this->assertSame([1 => 'active'], $this->members(10));

        $this->poll([1]);
        $this->assertSame([], $this->members(10));
        $this->assertSame([1 => 'active'], $this->members());

        $this->discover(ifStackTable: $vlanTable);
        $this->poll([]);
        $this->assertSame([1 => 'active'], $this->members(10));
        $this->assertSame([], $this->events());
    }

    public function testAlertRuleOnlyMatchesDroppedLagMembers(): void
    {
        $this->discover(ifStackTable: new SnmpResponse(['IF-MIB::ifStackStatus[10][1]' => 'notInService']));
        $this->assertSame([], $this->alertingPorts());

        $this->discover([1, 2]);
        $this->assertSame([], $this->alertingPorts());

        $this->poll([1]);
        $this->assertSame(['Eth1/2'], $this->alertingPorts());
    }

    public function testFailedWalkKeepsTheMembers(): void
    {
        $timeout = new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $error = "Error in packet.\nReason: (genError) A general failure occured";
        $partialIfStack = new SnmpResponse(['IF-MIB::ifStackStatus[100][1]' => 'active'], $error, 2);
        $partialLag = new SnmpResponse(['IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID[1]' => '100'], $error, 2);

        $this->discover([1, 2]);
        $this->poll(ifStackTable: $timeout);
        $this->poll(ifStackTable: $partialIfStack);
        $this->poll(lagTable: $timeout);
        $this->poll(lagTable: $partialLag);

        $this->assertSame([1 => 'active', 2 => 'active'], $this->members());
        $this->assertSame([], $this->events());
    }

    /**
     * @param  int[]  $members
     */
    private function discover(array $members = [], ?SnmpResponse $ifStackTable = null): void
    {
        (new PortsStack)->discover($this->os($members, $ifStackTable));
    }

    /**
     * @param  int[]  $members
     */
    private function poll(array $members = [], ?SnmpResponse $ifStackTable = null, ?SnmpResponse $lagTable = null): void
    {
        (new PortsStack)->poll($this->os($members, $ifStackTable, $lagTable), Mockery::mock(DataStorageInterface::class));
    }

    /**
     * @param  int[]  $members  ifIndexes the LAG-MIB reports in Po100, unless there is a $lagTable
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
        $backend->shouldReceive('walk')->andReturnUsing(
            fn (string $target, string $oid): SnmpResponse => [
                'IF-MIB::ifStackStatus' => $ifStackTable,
                'IEEE8023-LAG-MIB::dot3adAggPortSelectedAggID' => $lagTable,
            ][$oid]
        );
        $this->app->instance(SnmpBackendInterface::class, $backend);

        DeviceCache::setPrimary($this->device->device_id);
        $deviceArray = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    /**
     * @return array<int, string> status by member ifIndex
     */
    private function members(int $lowIfIndex = 100): array
    {
        return $this->device->portsStack()
            ->where('low_ifIndex', $lowIfIndex)
            ->orderBy('high_ifIndex')
            ->pluck('ifStackStatus', 'high_ifIndex')
            ->all();
    }

    /**
     * @return string[]
     */
    private function events(): array
    {
        return Eventlog::where('device_id', $this->device->device_id)
            ->where('type', 'interface')
            ->orderBy('event_id')
            ->pluck('message')
            ->all();
    }

    /**
     * @return string[] names of the ports matched by the rule in the collection
     */
    private function alertingPorts(): array
    {
        $rules = json_decode((string) file_get_contents(resource_path('definitions/alert_rules.json')), true);
        $rule = array_column($rules, 'builder', 'name')['LAG member dropped from bundle'];
        $sql = QueryBuilderParser::fromJson($rule)->toSql();

        return array_column(DB::select($sql, [$this->device->device_id]), 'ifName');
    }
}
