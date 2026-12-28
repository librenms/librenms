<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Models\Device;
use App\Models\Port;
use App\Models\PortVlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class VlanPortsTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create(['os' => 'generic']);
        foreach (range(1, 4) as $ifIndex) {
            Port::factory()->create(['device_id' => $this->device->device_id, 'ifIndex' => $ifIndex]);
        }
    }

    /**
     * dot1qVlanCurrentTable is indexed by dot1qVlanTimeMark.dot1qVlanIndex,
     * some agents (EtherWAN) index it by dot1qVlanIndex only
     */
    #[DataProvider('currentTableIndexes')]
    public function testCurrentTableIsReadWithAndWithoutTimeMark(string $timeMark): void
    {
        $walks = [];
        foreach (['10' => ['C0', 'C0'], '20' => ['30', 'F0']] as $vlan => [$untagged, $egress]) {
            $walks['Q-BRIDGE-MIB::dot1qVlanCurrentUntaggedPorts']["Q-BRIDGE-MIB::dot1qVlanCurrentUntaggedPorts$timeMark" . "[$vlan]"] = $untagged;
            $walks['Q-BRIDGE-MIB::dot1qVlanCurrentEgressPorts']["Q-BRIDGE-MIB::dot1qVlanCurrentEgressPorts$timeMark" . "[$vlan]"] = $egress;
        }

        $this->assertSame([
            [10, 1, 1],
            [10, 2, 1],
            [20, 1, 0],
            [20, 2, 0],
            [20, 3, 1],
            [20, 4, 1],
        ], $this->vlanPorts($walks));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function currentTableIndexes(): array
    {
        return [
            'time mark and vlan' => ['[0]'],
            'vlan only' => [''],
        ];
    }

    /**
     * @param  array<string, array<string, string>>  $walks
     * @return list<array{int, int, int}>
     */
    private function vlanPorts(array $walks): array
    {
        $walks['BRIDGE-MIB::dot1dBasePortIfIndex'] = [
            'BRIDGE-MIB::dot1dBasePortIfIndex[1]' => '1',
            'BRIDGE-MIB::dot1dBasePortIfIndex[2]' => '2',
            'BRIDGE-MIB::dot1dBasePortIfIndex[3]' => '3',
            'BRIDGE-MIB::dot1dBasePortIfIndex[4]' => '4',
        ];

        $query = Mockery::mock(SnmpQueryBuilder::class);
        foreach (['cache', 'context', 'allowUnordered', 'numericIndex', 'mibDir'] as $option) {
            $query->shouldReceive($option)->andReturnSelf();
        }
        $query->shouldReceive('get')->andReturn(new SnmpResponse(['Q-BRIDGE-MIB::dot1qVlanVersionNumber.0' => '2']));
        $query->shouldReceive('walk')->andReturnUsing(function (array|string $oids) use ($walks): SnmpResponse {
            $values = [];
            foreach ((array) $oids as $oid) {
                $values += $walks[$oid] ?? [];
            }

            return new SnmpResponse($values);
        });
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $deviceArray = $this->device->toArray();
        $ports = $this->device->ports()->pluck('ifIndex', 'port_id');

        return OS::make($deviceArray)->discoverVlanPorts(collect())
            ->map(fn (PortVlan $portVlan): array => [(int) $portVlan->vlan, (int) $ports[$portVlan->port_id], (int) $portVlan->untagged])
            ->sort()->values()->all();
    }
}
