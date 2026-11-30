<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\Modules\PortsPoe;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Tests\Mocks\SnmprecSnmpBackend;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class PortsPoeTest extends DBTestCase
{
    use DatabaseTransactions;

    /**
     * @param  array<string, int|null>  $expected
     */
    #[DataProvider('recordedDevices')]
    public function testRecordedPowerIsMappedToPorts(string $osName, string $snmprec, int $count, int $ifIndex, array $expected): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os($osName, $snmprec);
        foreach (\SnmpQuery::walk(['IF-MIB::ifDescr', 'IF-MIB::ifName'])->valuesByIndex() as $index => $names) {
            Port::factory()->for($os->getDevice())->create([
                'ifIndex' => $index,
                'ifDescr' => $names['IF-MIB::ifDescr'] ?? '',
                'ifName' => $names['IF-MIB::ifName'] ?? '',
            ]);
        }

        $this->assertInstanceOf(PoePolling::class, $os);
        $power = $os->pollPoe();

        $this->assertCount($count, $power);
        $port_id = Port::where('device_id', $os->getDeviceId())->where('ifIndex', $ifIndex)->value('port_id');
        $this->assertSame($expected, $power[$port_id]->fields());
    }

    /**
     * @return array<string, array{string, string, int, int, array<string, int|null>}>
     */
    public static function recordedDevices(): array
    {
        return [
            'cisco' => ['ios', 'ios_2960x', 120, 10103, ['PortPwrAllocated' => 16800, 'PortPwrAvailable' => 16800, 'PortConsumption' => 6952, 'PortMaxPwrDrawn' => 8904]],
            'huawei' => ['vrp', 'vrp_5720', 48, 6, ['PortPwrAllocated' => 0, 'PortPwrAvailable' => 30000, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => 0]],
            'tp-link in 0.1W' => ['jetstream', 'jetstream_sg2218p', 16, 49154, ['PortPwrAllocated' => 7000, 'PortPwrAvailable' => 7000, 'PortConsumption' => 2600, 'PortMaxPwrDrawn' => 7000]],
            'brocade' => ['ironware', 'ironware', 53, 1, ['PortPwrAllocated' => 0, 'PortPwrAvailable' => 0, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => 0]],
            'alcatel virtual chassis' => ['aos7', 'aos7', 48, 1003, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 95000, 'PortConsumption' => 10000, 'PortMaxPwrDrawn' => null]],
            'linksys' => ['linksys-ss', 'linksys-ss_lgs318p', 18, 49, ['PortPwrAllocated' => 30000, 'PortPwrAvailable' => 30000, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => 30000]],
        ];
    }

    public function testPollingWritesThePoeRrdOfEachValidPort(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('ios', 'ios_2960x');
        $device = $os->getDevice();
        $first = Port::factory()->for($device)->create(['ifIndex' => 10101, 'ifName' => 'Gi1/0/1']);
        Port::factory()->for($device)->create(['ifIndex' => 10102, 'disabled' => 1]);
        Port::factory()->for($device)->create(['ifIndex' => 10104, 'deleted' => 1]);
        $third = Port::factory()->for($device)->create(['ifIndex' => 10103, 'ifName' => 'Gi1/0/3']);

        $writes = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->twice()->withArgs(function (string $measurement, array $fields, array $tags, array $meta) use (&$writes): bool {
            foreach (array_keys($fields) as $field) {
                $this->assertTrue($meta['rrd_def']->isValidDataset($field), "$field is not a dataset of the rrd");
            }
            $writes[$meta['rrd_name']] = [$measurement, $tags, $fields];

            return true;
        });

        (new PortsPoe)->poll($os, $datastore);

        $this->assertSame([
            Rrd::portName($first->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/1'], ['PortPwrAllocated' => 7000, 'PortPwrAvailable' => 7000, 'PortConsumption' => 2509, 'PortMaxPwrDrawn' => 2777]],
            Rrd::portName($third->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/3'], ['PortPwrAllocated' => 16800, 'PortPwrAvailable' => 16800, 'PortConsumption' => 6952, 'PortMaxPwrDrawn' => 8904]],
        ], $writes);
    }

    public function testCiscoMapsPortsByNameWithoutTheStackMib(): void
    {
        $os = $this->os('ios', 'ios');
        // Catalyst 9x00 power is indexed without the subslot
        $catalyst = Port::factory()->for($os->getDevice())->create(['ifIndex' => 11, 'ifDescr' => 'GigabitEthernet1/0/5']);
        $fast = Port::factory()->for($os->getDevice())->create(['ifIndex' => 12, 'ifDescr' => 'FastEthernet2/3']);
        Port::factory()->for($os->getDevice())->create(['ifIndex' => 13, 'ifDescr' => 'Vlan1']);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->with(Mockery::type('array'))->once()->andReturn(new SnmpResponse([
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated.1.5' => '15400',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrConsumption.1.5' => '4100',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated.2.3' => '30000',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated.3.1' => '30000',
        ]));
        $query->shouldReceive('walk')->with('CISCO-STACK-MIB::portIfIndex')->once()->andReturn(new SnmpResponse([]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $this->assertInstanceOf(PoePolling::class, $os);
        $power = $os->pollPoe();

        $this->assertSame([$catalyst->port_id, $fast->port_id], array_keys($power));
        $this->assertSame(['PortPwrAllocated' => 15400, 'PortPwrAvailable' => null, 'PortConsumption' => 4100, 'PortMaxPwrDrawn' => null], $power[$catalyst->port_id]->fields());
        $this->assertSame(30000, $power[$fast->port_id]->allocated);
    }

    public function testDevicesWithoutPoeSupportAreNotPolled(): void
    {
        $os = $this->os('linux', 'linux');

        $this->assertFalse((new PortsPoe)->shouldPoll($os));
    }

    private function os(string $osName, string $snmprec): OS
    {
        $device = Device::factory()->create(['hostname' => $snmprec, 'os' => $osName]);
        DeviceCache::setPrimary($device->device_id);
        $attributes = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($attributes);
    }
}
