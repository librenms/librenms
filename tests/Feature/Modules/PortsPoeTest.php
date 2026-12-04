<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use App\Models\PortPoe;
use App\Models\Sensor;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\Modules\PortsPoe;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Tests\Mocks\SnmprecSnmpBackend;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class PortsPoeTest extends DBTestCase
{
    use DatabaseTransactions;

    /**
     * @param  array<string, float|null>  $expected
     */
    #[DataProvider('recordedDevices')]
    public function testRecordedPowerIsMappedToPorts(string $osName, string $snmprec, int $count, int $ifIndex, array $expected, ?string $status = null, ?bool $enabled = null, ?int $class = null): void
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

        if ($os instanceof PoeDiscovery) {
            $module = new PortsPoe;
            $datastore = Mockery::mock(WriteInterface::class);
            $datastore->shouldReceive('write');
            $module->discover($os);
            $module->poll($os, $datastore);
            $power = $os->getDevice()->portsPoe()->get()->keyBy('port_id');
        } else {
            $this->assertInstanceOf(PoePolling::class, $os);
            $power = $os->pollPoe()->keyBy('port_id');
        }

        $this->assertCount($count, $power);
        $port_id = Port::where('device_id', $os->getDeviceId())->where('ifIndex', $ifIndex)->value('port_id');
        $this->assertSame($expected, $power[$port_id]->only(['allocated', 'available', 'consumption', 'peak']));
        $this->assertSame($status, $power[$port_id]->status?->value);
        $this->assertSame($enabled, $power[$port_id]->enabled);
        $this->assertSame($class, $power[$port_id]->class);
    }

    /**
     * @return array<string, array{string, string, int, int, array<string, float|null>, 5?: ?string, 6?: ?bool, 7?: int}>
     */
    public static function recordedDevices(): array
    {
        return [
            'cisco' => ['ios', 'ios_2960x', 120, 10103, ['allocated' => 16.8, 'available' => 16.8, 'consumption' => 6.952, 'peak' => 8.904], null, true],
            'huawei status and class' => ['vrp', 'vrp_5720-vrf', 144, 62, ['allocated' => 30.0, 'available' => 30.0, 'consumption' => 6.307, 'peak' => 8.798], 'on', true, 4],
            'huawei enabled at zero draw' => ['vrp', 'vrp_5720', 48, 6, ['allocated' => 0.0, 'available' => 30.0, 'consumption' => 0.0, 'peak' => 0.0], null, true],
            'tp-link in 0.1W' => ['jetstream', 'jetstream_sg2218p', 16, 49154, ['allocated' => null, 'available' => 7.0, 'consumption' => 2.6, 'peak' => null], 'on', true, 3],
            'brocade disabled' => ['ironware', 'ironware', 53, 1, ['allocated' => null, 'available' => 0.0, 'consumption' => 0.0, 'peak' => null], null, false],
            'alcatel virtual chassis' => ['aos7', 'aos7', 48, 1003, ['allocated' => null, 'available' => 95.0, 'consumption' => 10.0, 'peak' => null]],
            'linksys disabled' => ['linksys-ss', 'linksys-ss_lgs318p', 18, 49, ['allocated' => null, 'available' => 30.0, 'consumption' => 0.0, 'peak' => null], null, false],
            'cisco small business' => ['ciscosb', 'ciscosb_sg300-28pp', 24, 49, ['allocated' => null, 'available' => 31.5, 'consumption' => 3.9, 'peak' => null], 'on', true],
            'eltex' => ['eltex-mes23xx', 'eltex-mes23xx_mes2324p', 24, 49, ['allocated' => null, 'available' => 30.0, 'consumption' => 3.9, 'peak' => null], null, true],
            'netonix mode only' => ['netonix', 'netonix_wispswitch', 14, 2, ['allocated' => null, 'available' => null, 'consumption' => null, 'peak' => null], '48vh', true],
            'routeros in 0.1W' => ['routeros', 'routeros_rb5009upr+s+', 8, 2, ['allocated' => null, 'available' => null, 'consumption' => 9.1, 'peak' => null], 'on'],
            'swos fault with zero draw' => ['swos', 'swos_css610-8p-2s+', 8, 1, ['allocated' => null, 'available' => null, 'consumption' => 0.0, 'peak' => null], 'short_circuit'],
        ];
    }

    public function testPollingWritesThePoeRrdOfEachValidPort(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('ios', 'ios_2960x');
        $device = $os->getDevice();
        $first = Port::factory()->for($device)->create(['ifIndex' => 10101, 'ifName' => 'Gi1/0/1']);
        $disabled = Port::factory()->for($device)->create(['ifIndex' => 10102, 'disabled' => 1]);
        $deleted = Port::factory()->for($device)->create(['ifIndex' => 10104, 'deleted' => 1]);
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

        $module = new PortsPoe;
        $module->discover($os);
        DB::enableQueryLog();
        try {
            $module->poll($os, $datastore);
            $updates = collect(DB::getQueryLog())->filter(fn (array $entry) => preg_match('/^(update|insert into) .*ports_poe/i', $entry['query']));
            $this->assertCount(1, $updates);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([
            Rrd::portName($first->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/1'], ['PortPwrAllocated' => 7000, 'PortPwrAvailable' => 7000, 'PortConsumption' => 2509, 'PortMaxPwrDrawn' => 2777]],
            Rrd::portName($third->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/3'], ['PortPwrAllocated' => 16800, 'PortPwrAvailable' => 16800, 'PortConsumption' => 6952, 'PortMaxPwrDrawn' => 8904]],
        ], $writes);
        $this->assertSame(2.509, $first->poe?->consumption);
        $this->assertSame(8.904, $third->poe?->peak);
        $this->assertNull($disabled->poe);
        $this->assertNull($deleted->poe);
    }

    public function testDiscoveryOwnsThePortListAndPollingUpdatesExistingPorts(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('netonix', 'netonix_wispswitch');
        DevicePollingMethod::factory()->for($os->getDevice())->create();
        DeviceCache::refresh($os->getDeviceId());
        $port = Port::factory()->for($os->getDevice())->create(['ifIndex' => 2]);
        $stopped = Port::factory()->for($os->getDevice())->create(['ifIndex' => 3]);
        $newPort = Port::factory()->for($os->getDevice())->create(['ifIndex' => 4]);
        $otherDeviceSample = PortPoe::factory()->create();
        $oid = 'NETONIX-SWITCH-MIB::poeStatus';
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $timeout = new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $query->shouldReceive('walk')->with($oid)->times(6)->andReturn(
            new SnmpResponse(["$oid.2" => '5', "$oid.3" => '3']),
            new SnmpResponse(["$oid.2" => '1', "$oid.4" => '3']),
            $timeout,
            $timeout,
            new SnmpResponse([]),
            new SnmpResponse([]),
        );
        $this->app->instance(SnmpQueryBuilder::class, $query);
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        $module = new PortsPoe;

        $this->assertFalse($module->shouldPoll($os));
        $module->poll($os, $datastore);
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));
        $this->assertNull($port->poe()->value('status'));
        $stopped->poe()->update(['consumption' => 5.0, 'class' => 3, 'enabled' => true, 'status' => PoeStatus::On]);

        $module->poll($os, $datastore);
        $stoppedReading = $stopped->poe()->firstOrFail();
        $this->assertNull($stoppedReading->status);
        $this->assertNull($stoppedReading->enabled);
        $this->assertNull($stoppedReading->consumption);
        $this->assertNull($stoppedReading->class);
        $this->assertFalse($newPort->poe()->exists());

        $module->poll($os, $datastore);
        $module->discover($os);

        $this->assertTrue($module->dataExists($os->getDevice()));
        $this->assertSame(PoeStatus::Off, $port->poe->status);
        $this->assertFalse($port->poe->enabled);
        $this->assertNull($port->poe->consumption);

        $module->poll($os, $datastore);
        $this->assertNull($port->poe()->firstOrFail()->status);
        $this->assertNull($port->poe()->value('enabled'));

        $module->discover($os);
        $this->assertFalse($module->dataExists($os->getDevice()));
        $this->assertFalse($module->shouldPoll($os));

        PortPoe::factory()->for($port)->create();
        $this->assertSame(1, $module->cleanup($os->getDevice()));
        $this->assertModelExists($otherDeviceSample);
    }

    public function testLatestReadingsAreSavedWhenTheGraphDatastoreFails(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('ios', 'ios_2960x');
        $port = Port::factory()->for($os->getDevice())->create(['ifIndex' => 10101]);
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->once()->andThrow(new RuntimeException('Graph datastore unavailable'));

        $module = new PortsPoe;
        $module->discover($os);
        $this->expectExceptionMessageIsOrContains('Graph datastore unavailable');
        try {
            $module->poll($os, $datastore);
        } finally {
            $this->assertSame(2.509, $port->poe?->consumption);
        }
    }

    public function testPoeViewsShowDrawAndModeForTheRequestedDevice(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create(['ifAlias' => 'Hallway access point']);
        PortPoe::factory()->for($port)->create(['consumption' => 4.5, 'status' => 'on', 'class' => 4]);
        $modeOnly = Port::factory()->for($device)->create();
        PortPoe::factory()->for($modeOnly)->create([
            'status' => '48vh', 'consumption' => null, 'available' => null, 'allocated' => null, 'peak' => null,
        ]);
        PortPoe::factory()->create(['consumption' => 99.999]);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeText('4.5 W')
            ->assertSeeTextInOrder(['Class', 'Hallway access point'])
            ->assertSeeText('48VH')
            ->assertDontSeeText('99.999 W');

        $this->get(route('device.port', ['device' => $device, 'port' => $modeOnly, 'view' => 'poe']))
            ->assertSeeText('Latest PoE readings')
            ->assertSeeText('48VH')
            ->assertDontSeeText('Power draw')
            ->assertDontSeeText('PoE power history');
    }

    public function testPortsShowAnIndicatorForEnabledPoeAtZeroDrawAndGroupPoeBySetting(): void
    {
        $device = Device::factory()->create();
        $unknown = Port::factory()->for($device)->create(['ifIndex' => 1, 'ifAlias' => 'Unreported setting']);
        $disabled = Port::factory()->for($device)->create(['ifIndex' => 2, 'ifAlias' => 'Disabled outlet']);
        $enabled = Port::factory()->for($device)->create(['ifIndex' => 3, 'ifAlias' => 'Idle enabled outlet']);
        PortPoe::factory()->for($unknown)->create(['enabled' => null, 'consumption' => 0, 'status' => null]);
        PortPoe::factory()->for($disabled)->create(['enabled' => false, 'consumption' => 0, 'status' => null]);
        PortPoe::factory()->for($enabled)->create(['enabled' => true, 'consumption' => 0, 'status' => 'off']);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.ports', ['device' => $device, 'view' => 'basic']))
            ->assertSee('aria-label="PoE enabled"', false)
            ->assertSee(route('device.port', ['device' => $device, 'port' => $enabled, 'view' => 'poe']))
            ->assertDontSee(route('device.port', ['device' => $device, 'port' => $disabled, 'view' => 'poe']))
            ->assertDontSee(route('device.port', ['device' => $device, 'port' => $unknown, 'view' => 'poe']));

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeTextInOrder(['Idle enabled outlet', 'PoE enabled', 'Disabled outlet', 'PoE disabled', 'Unreported setting', 'PoE setting unknown']);

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe' => ['eq' => 'disabled']]]))
            ->assertSeeText('Disabled outlet')
            ->assertDontSeeText('Idle enabled outlet')
            ->assertDontSeeText('Unreported setting')
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe' => ['eq' => 'unknown']]]));

        // the other port lists filter by PoE too
        $this->get(route('device.ports', ['device' => $device, 'view' => 'basic', 'filter' => ['poe' => ['eq' => 'unknown']]]))
            ->assertSeeText('Unreported setting')
            ->assertDontSeeText('Idle enabled outlet')
            ->assertDontSeeText('Disabled outlet');
    }

    public function testDeviceOverviewSummarizesItsActivePoePortsAndLinksToThePoeTab(): void
    {
        $device = Device::factory()->create();
        $drawing = Port::factory()->for($device)->create();
        $disabledPoe = Port::factory()->for($device)->create();
        $disabledPort = Port::factory()->for($device)->create(['disabled' => 1]);
        PortPoe::factory()->for($drawing)->create(['consumption' => 2.75, 'enabled' => true]);
        PortPoe::factory()->for($disabledPoe)->create(['consumption' => 0, 'enabled' => false]);
        PortPoe::factory()->for($disabledPort)->create(['consumption' => 30, 'enabled' => true]);
        PortPoe::factory()->create(['consumption' => 45, 'enabled' => true]);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.overview', ['device' => $device]))
            ->assertSee('href="' . route('device.ports', ['device' => $device, 'view' => 'poe']) . '"', false)
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe' => ['eq' => 'enabled']]]))
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe' => ['eq' => 'disabled']]]))
            ->assertSeeTextInOrder(['2.75 W', 'PoE enabled', '1', 'PoE disabled', '1'])
            ->assertDontSeeText('PoE setting unknown');
    }

    public function testPoeTabOffersGraphsAndShowsPoeVoltage(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create(['ifIndex' => 5, 'ifAlias' => 'Camera']);
        PortPoe::factory()->for($port)->create(['consumption' => 4.5]);
        $modeOnly = Port::factory()->for($device)->create(['ifIndex' => 6]);
        PortPoe::factory()->for($modeOnly)->create([
            'status' => PoeStatus::On, 'consumption' => null, 'available' => null, 'allocated' => null, 'peak' => null,
        ]);
        $voltage = Sensor::factory()->for($device)->create([
            'sensor_class' => 'voltage', 'sensor_descr' => 'ether5 POE', 'sensor_current' => 53.4, 'group' => 'poe',
            'entPhysicalIndex' => 5, 'entPhysicalIndex_measured' => 'ports',
        ]);
        $user = User::factory()->read()->create(['enabled' => 1]);

        $this->actingAs($user)
            ->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeText('Graphs')
            ->assertSeeTextInOrder(['Voltage', 'Camera', '53.4 V'])
            ->assertDontSee('type=port_poe', false);

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'graphs' => 1]))
            ->assertSee("from=-1d&amp;id=$port->port_id", false)
            ->assertDontSee("from=-1d&amp;id=$modeOnly->port_id", false)
            ->assertSee("sensor_voltage&amp;from=-1d&amp;id=$voltage->sensor_id", false);

        $this->get(route('device.port', ['device' => $device, 'port' => $port, 'view' => 'poe']))
            ->assertSeeTextInOrder(['Voltage', '53.4 V'])
            ->assertSee("sensor_voltage&amp;from=-1d&amp;id=$voltage->sensor_id", false);

        $this->get(route('device.overview', ['device' => $device]))
            ->assertDontSee("sensor_voltage&amp;from=-1d&amp;id=$voltage->sensor_id", false);
    }

    public function testPoeReadingsCanBeFiltered(): void
    {
        $device = Device::factory()->create();
        $camera = Port::factory()->for($device)->create(['ifIndex' => 1, 'ifAlias' => 'Camera']);
        $phone = Port::factory()->for($device)->create(['ifIndex' => 2, 'ifAlias' => 'Phone']);
        $idle = Port::factory()->for($device)->create(['ifIndex' => 3, 'ifAlias' => 'Idle']);
        PortPoe::factory()->for($camera)->create(['consumption' => 12.5, 'status' => PoeStatus::On, 'class' => 4, 'enabled' => true, 'allocated' => null]);
        PortPoe::factory()->for($phone)->create(['consumption' => 3.2, 'status' => PoeStatus::On, 'class' => 2, 'enabled' => true, 'allocated' => null]);
        PortPoe::factory()->for($idle)->create(['consumption' => 0, 'status' => PoeStatus::WaitingForLoad, 'class' => null, 'enabled' => true, 'allocated' => null]);
        $this->actingAs(User::factory()->read()->create(['enabled' => 1]));

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSee('PoE status')
            ->assertSee('PoE class')
            ->assertSee('Class 4')
            ->assertSee('PoE power draw (W)')
            ->assertDontSee('PoE allocated power (W)', false);

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe.consumption' => ['gt' => 5]]]))
            ->assertSeeText('Camera')
            ->assertDontSeeText('Phone')
            ->assertDontSeeText('Idle');

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'filter' => ['poe.status' => ['eq' => 'waiting_for_load']]]))
            ->assertSeeText('Idle')
            ->assertDontSeeText('Camera');

        $this->get(route('device.ports', ['device' => $device, 'view' => 'basic', 'filter' => ['poe.class' => ['eq' => 2]]]))
            ->assertSeeText('Phone')
            ->assertDontSeeText('Camera');
    }

    public function testPoeTabShowsSupplyVoltagesOfPortGroups(): void
    {
        $device = Device::factory()->create();
        PortPoe::factory()->for(Port::factory()->for($device))->create();
        $rail = Sensor::factory()->for($device)->create([
            'sensor_class' => 'voltage', 'sensor_descr' => 'Board 24V Ports 1-12', 'sensor_current' => 25.2, 'group' => 'poe',
            'entPhysicalIndex' => null, 'entPhysicalIndex_measured' => null,
        ]);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeTextInOrder(['Supply voltage', 'Board 24V Ports 1-12', '25.2 V'])
            ->assertDontSee("sensor_voltage&amp;from=-1d&amp;id=$rail->sensor_id", false);

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'graphs' => 1]))
            ->assertSee("sensor_voltage&amp;from=-1d&amp;id=$rail->sensor_id", false);
    }

    public function testPollingImpliesEnabledFromTheStatusOrDraw(): void
    {
        $os = $this->os('routeros', 'routeros_rb5009upr+s+');
        $byStatus = Port::factory()->for($os->getDevice())->create(['ifIndex' => 2]);
        $byDraw = Port::factory()->for($os->getDevice())->create(['ifIndex' => 3]);
        $fault = Port::factory()->for($os->getDevice())->create(['ifIndex' => 4]);
        foreach ([$byStatus, $byDraw, $fault] as $port) {
            PortPoe::factory()->for($port)->create();
        }
        $status = 'MIKROTIK-MIB::mtxrPOEStatus';
        $power = 'MIKROTIK-MIB::mtxrPOEPower';
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('displayHints')->andReturnSelf();
        $query->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            "$status.2" => '3', "$power.2" => '0', // on
            "$power.3" => '45',
            "$status.4" => '5', "$power.4" => '0', // short circuit
        ]));
        $this->app->instance(SnmpQueryBuilder::class, $query);
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write');

        (new PortsPoe)->poll($os, $datastore);

        $this->assertTrue($byStatus->poe->enabled);
        $this->assertTrue($byDraw->poe->enabled);
        $this->assertSame(4.5, $byDraw->poe->consumption);
        $this->assertNull($fault->poe->enabled);
    }

    public function testDeviceOverviewShowsPoeModesWithoutInventingAReading(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create();
        PortPoe::factory()->for($port)->create(['consumption' => null, 'enabled' => true, 'status' => '48vh']);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.overview', ['device' => $device]))
            ->assertSeeText('PoE enabled');

        $port->update(['deleted' => 1]);

        $this->get(route('device.overview', ['device' => $device]))
            ->assertDontSeeText('PoE enabled');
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
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable.1.5' => '1',
            'POWER-ETHERNET-MIB::pethPsePortDetectionStatus.1.5' => '3',
            'POWER-ETHERNET-MIB::pethPsePortPowerClassifications.1.5' => '5',
            'POWER-ETHERNET-MIB::pethPsePortDetectionStatus.2.3' => '1',
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable.2.3' => '2',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated.2.3' => '30000',
            'CISCO-POWER-ETHERNET-EXT-MIB::cpeExtPsePortPwrAllocated.3.1' => '30000',
        ]));
        $query->shouldReceive('walk')->with('CISCO-STACK-MIB::portIfIndex')->once()->andReturn(new SnmpResponse([]));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $this->assertInstanceOf(PoePolling::class, $os);
        $power = $os->pollPoe()->keyBy('port_id');

        $this->assertSame([$catalyst->port_id, $fast->port_id], $power->keys()->all());
        $this->assertSame(['allocated' => 15.4, 'available' => null, 'consumption' => 4.1, 'peak' => null], $power[$catalyst->port_id]->only(['allocated', 'available', 'consumption', 'peak']));
        $this->assertSame(30.0, $power[$fast->port_id]->allocated);
        $this->assertTrue($power[$catalyst->port_id]->enabled);
        $this->assertFalse($power[$fast->port_id]->enabled);
        $this->assertSame(PoeStatus::On, $power[$catalyst->port_id]->status);
        $this->assertSame(4, $power[$catalyst->port_id]->class);
        $this->assertSame(PoeStatus::Disabled, $power[$fast->port_id]->status);
        $this->assertNull($power[$fast->port_id]->class);
    }

    public function testCiscoSmallBusinessPollsOnlyDiscoveredColumns(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('ciscosb', 'ciscosb_sg300-28pp');
        DevicePollingMethod::factory()->for($os->getDevice())->create();
        DeviceCache::refresh($os->getDeviceId());
        $ports = [];
        foreach ([1 => 'on', 2 => 'overload', 3 => 'disabled', 4 => 'waiting_for_load', 5 => 'off'] as $ifIndex => $expected) {
            $ports[$expected] = Port::factory()->for($os->getDevice())->create([
                'ifIndex' => $ifIndex,
                'ifDescr' => 'GigabitEthernet1/0/' . ($ifIndex + 20),
            ]);
        }
        $output = 'rlPethPsePortOutputPower';
        $description = 'rlPethPsePortStatusDescription';
        $operLimit = 'rlPethPsePortOperPowerLimit';
        $limit = 'rlPethPsePortPowerLimit';
        $admin = 'pethPsePortAdminEnable';
        $descriptions = [
            1 => 'Port is on - valid capacitor/resistor detected',
            2 => 'Port is off. Overload state',
            3 => 'Port is off. User setting',
            4 => 'Port is off - detection is in process',
            5 => 'Port is off. Main supply voltage is high',
        ];
        $powerValues = ["$output.1.1" => '3900', "$output.1.2" => '0', "$output.1.3" => '0', "$output.1.4" => '0', "$output.1.5" => '0'];
        $descriptionValues = [];
        foreach ($descriptions as $index => $value) {
            $descriptionValues["$description.1.$index"] = $value;
        }

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('mibs')->with(['CISCOSB-POE-MIB', 'POWER-ETHERNET-MIB'], false)->twice()->andReturnSelf();
        $query->shouldReceive('hideMib')->twice()->andReturnSelf();
        $query->shouldReceive('walk')->with($output)->twice()->andReturn(new SnmpResponse($powerValues));
        $query->shouldReceive('walk')->with($description)->twice()->andReturn(new SnmpResponse($descriptionValues));
        $query->shouldReceive('walk')->with($operLimit)->once()
            ->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));
        $query->shouldReceive('walk')->with($limit)->twice()->andReturn(
            new SnmpResponse(["$limit.1.1" => '30000']),
            new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1),
        );
        $query->shouldReceive('walk')->with($admin)->twice()->andReturn(new SnmpResponse(["$admin.1.21" => '2']));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $module = new PortsPoe;
        $this->assertTrue($module->shouldDiscover($os));
        $module->discover($os);

        $attributes = DeviceCache::refresh($os->getDeviceId())->toArray();
        $os = OS::make($attributes);
        $this->assertTrue($module->shouldPoll($os));
        $this->assertSame("$output,$limit,$description,$admin", $os->getDevice()->getAttrib('marvell_poe_columns'));
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->times(5);
        $module->poll($os, $datastore);

        foreach ($ports as $expected => $port) {
            $this->assertSame($expected, $port->poe->status?->value);
        }
        $this->assertSame(3.9, $ports['on']->poe->consumption);
        $this->assertFalse($ports['on']->poe->enabled);
    }

    public function testCiscoSmallBusinessPollsEnableStateWhenTheVendorColumnsTimeOut(): void
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $os = $this->os('ciscosb', 'ciscosb_sg350x-24p');
        DevicePollingMethod::factory()->for($os->getDevice())->create();
        DeviceCache::refresh($os->getDeviceId());
        $port = Port::factory()->for($os->getDevice())->create(['ifIndex' => 49, 'ifDescr' => 'GigabitEthernet1/0/1']);
        $unreportedPort = Port::factory()->for($os->getDevice())->create(['ifIndex' => 50]);
        $newPort = Port::factory()->for($os->getDevice())->create(['ifIndex' => 51]);
        $unrelatedPort = Port::factory()->for($os->getDevice())->create(['ifIndex' => 1, 'ifDescr' => 'Vlan1']);
        PortPoe::factory()->for($port)->create(['consumption' => 3.9]);
        PortPoe::factory()->for($unreportedPort)->create(['consumption' => 5.0]);

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('mibs')->with(['CISCOSB-POE-MIB', 'POWER-ETHERNET-MIB'], false)->times(5)->andReturnSelf();
        $query->shouldReceive('hideMib')->times(5)->andReturnSelf();
        $admin = 'pethPsePortAdminEnable';
        $timeout = new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $empty = new SnmpResponse;
        $output = 'rlPethPsePortOutputPower';
        $query->shouldReceive('walk')->with($output)->times(3)->andReturn(
            new SnmpResponse(["$output.1.51" => '2100'], $timeout->stderr, $timeout->exitCode),
            $timeout,
            $empty,
        );
        foreach (['OperPowerLimit', 'PowerLimit', 'StatusDescription'] as $column) {
            $oid = "rlPethPsePort$column";
            $query->shouldReceive('walk')->with($oid)->times(3)->andReturn($timeout, $timeout, $empty);
        }
        $query->shouldReceive('walk')->with($admin)->times(5)->andReturn(
            new SnmpResponse(["$admin.1.1" => '2']),
            new SnmpResponse(["$admin.1.1" => '1']),
            $timeout,
            $timeout,
            new SnmpResponse(["$admin.1.1" => '1']),
        );
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $module = new PortsPoe;
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        $this->assertNull($os->getDevice()->getAttrib('marvell_poe_columns'));
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));
        $this->assertSame(5.0, $unreportedPort->poe()->value('consumption'));
        $this->assertTrue($newPort->poe()->exists());
        $this->assertSame($admin, $os->getDevice()->getAttrib('marvell_poe_columns'));
        $os->getDevice()->setAttrib('marvell_poe_columns', "POWER-ETHERNET-MIB::$admin");
        $module->poll($os, $datastore);
        $this->assertTrue($port->poe()->value('enabled'));
        $this->assertNull($port->poe()->value('consumption'));
        $this->assertNull($unreportedPort->poe()->firstOrFail()->consumption);
        $this->assertFalse($unrelatedPort->poe()->exists());

        $module->discover($os);
        $module->poll($os, $datastore);
        $this->assertTrue($port->poe()->value('enabled'));
        $this->assertSame("POWER-ETHERNET-MIB::$admin", $os->getDevice()->getAttrib('marvell_poe_columns'));

        $module->discover($os);
        $this->assertTrue($port->poe()->exists());
        $this->assertFalse($unreportedPort->poe()->exists());
        $this->assertFalse($newPort->poe()->exists());
    }

    public function testPoeIsEnabledGloballyByDefaultAndUnsupportedSystemsAreSkipped(): void
    {
        $os = $this->os('linux', 'linux');

        $this->assertTrue(LibrenmsConfig::getDefinitions()['poller_modules.ports-poe']['default']);
        $this->assertFalse((new PortsPoe)->shouldPoll($os));
    }

    public function testPoePollingRequiresAvailableSnmp(): void
    {
        $os = $this->os('netonix', 'netonix_wispswitch');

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
