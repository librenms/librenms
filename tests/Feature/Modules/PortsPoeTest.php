<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Data\WriteInterface;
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
     * @param  array<string, int|null>  $expected
     */
    #[DataProvider('recordedDevices')]
    public function testRecordedPowerIsMappedToPorts(string $osName, string $snmprec, int $count, int $ifIndex, array $expected, ?string $status = null, ?bool $enabled = null): void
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
        $this->assertSame($status, $power[$port_id]->status?->value);
        $this->assertSame($enabled, $power[$port_id]->enabled);
    }

    /**
     * @return array<string, array{string, string, int, int, array<string, int|null>, 5?: ?string, 6?: bool}>
     */
    public static function recordedDevices(): array
    {
        return [
            'cisco' => ['ios', 'ios_2960x', 120, 10103, ['PortPwrAllocated' => 16800, 'PortPwrAvailable' => 16800, 'PortConsumption' => 6952, 'PortMaxPwrDrawn' => 8904]],
            'huawei enabled at zero draw' => ['vrp', 'vrp_5720', 48, 6, ['PortPwrAllocated' => 0, 'PortPwrAvailable' => 30000, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => 0], null, true],
            'tp-link in 0.1W' => ['jetstream', 'jetstream_sg2218p', 16, 49154, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 7000, 'PortConsumption' => 2600, 'PortMaxPwrDrawn' => null], 'on', true],
            'brocade disabled' => ['ironware', 'ironware', 53, 1, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 0, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => null], null, false],
            'alcatel virtual chassis' => ['aos7', 'aos7', 48, 1003, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 95000, 'PortConsumption' => 10000, 'PortMaxPwrDrawn' => null]],
            'linksys disabled' => ['linksys-ss', 'linksys-ss_lgs318p', 18, 49, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 30000, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => null], null, false],
            'cisco small business' => ['ciscosb', 'ciscosb_sg300-28pp', 24, 49, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 31500, 'PortConsumption' => 3900, 'PortMaxPwrDrawn' => null]],
            'eltex' => ['eltex-mes23xx', 'eltex-mes23xx_mes2324p', 24, 49, ['PortPwrAllocated' => null, 'PortPwrAvailable' => 30000, 'PortConsumption' => 3900, 'PortMaxPwrDrawn' => null]],
            'netonix mode only' => ['netonix', 'netonix_wispswitch', 14, 2, ['PortPwrAllocated' => null, 'PortPwrAvailable' => null, 'PortConsumption' => null, 'PortMaxPwrDrawn' => null], '48vh', true],
            'routeros in 0.1W' => ['routeros', 'routeros_rb5009upr+s+', 8, 2, ['PortPwrAllocated' => null, 'PortPwrAvailable' => null, 'PortConsumption' => 9100, 'PortMaxPwrDrawn' => null], 'on', true],
            'swos fault with zero draw' => ['swos', 'swos_css610-8p-2s+', 8, 1, ['PortPwrAllocated' => null, 'PortPwrAvailable' => null, 'PortConsumption' => 0, 'PortMaxPwrDrawn' => null], 'short_circuit'],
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

        (new PortsPoe)->poll($os, $datastore);

        $this->assertSame([
            Rrd::portName($first->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/1'], ['PortPwrAllocated' => 7000, 'PortPwrAvailable' => 7000, 'PortConsumption' => 2509, 'PortMaxPwrDrawn' => 2777]],
            Rrd::portName($third->port_id, 'poe') => ['poe', ['ifName' => 'Gi1/0/3'], ['PortPwrAllocated' => 16800, 'PortPwrAvailable' => 16800, 'PortConsumption' => 6952, 'PortMaxPwrDrawn' => 8904]],
        ], $writes);
        $this->assertSame(2509.0, $first->poe?->consumption_mw);
        $this->assertSame(8904.0, $third->poe?->peak_mw);
        $this->assertNull($disabled->poe);
        $this->assertNull($deleted->poe);
    }

    public function testPollingStoresModeOnlyKeepsReadingsWhenTheDeviceDoesNotAnswerAndRemovesUnreportedPorts(): void
    {
        $os = $this->os('netonix', 'netonix_wispswitch');
        $port = Port::factory()->for($os->getDevice())->create(['ifIndex' => 2]);
        $stopped = Port::factory()->for($os->getDevice())->create(['ifIndex' => 3]);
        $otherDeviceSample = PortPoe::factory()->create();
        $oid = 'NETONIX-SWITCH-MIB::poeStatus';
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->with($oid)->times(4)->andReturn(
            new SnmpResponse(["$oid.2" => '5', "$oid.3" => '3']),
            new SnmpResponse(["$oid.2" => '1']),
            new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1),
            new SnmpResponse([]),
        );
        $this->app->instance(SnmpQueryBuilder::class, $query);
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        $module = new PortsPoe;

        $module->poll($os, $datastore);
        $this->assertSame(PoeStatus::Passive48vh, $port->poe()->value('status'));
        $this->assertSame(PoeStatus::Passive48v, $stopped->poe()->value('status'));

        $module->poll($os, $datastore);
        $this->assertFalse($stopped->poe()->exists());

        $module->poll($os, $datastore);

        $this->assertTrue($module->dataExists($os->getDevice()));
        $this->assertSame(PoeStatus::Off, $port->poe->status);
        $this->assertFalse($port->poe->enabled);
        $this->assertNull($port->poe->consumption_mw);

        $module->poll($os, $datastore);
        $this->assertFalse($module->dataExists($os->getDevice()));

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

        $this->expectExceptionMessage('Graph datastore unavailable');
        try {
            (new PortsPoe)->poll($os, $datastore);
        } finally {
            $this->assertSame(2509.0, $port->poe?->consumption_mw);
        }
    }

    public function testPoeViewsShowDrawAndModeForTheRequestedDevice(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create(['ifAlias' => 'Hallway access point']);
        PortPoe::factory()->for($port)->create(['consumption_mw' => 4500, 'status' => 'on']);
        $modeOnly = Port::factory()->for($device)->create();
        PortPoe::factory()->for($modeOnly)->create([
            'status' => '48vh', 'consumption_mw' => null, 'available_mw' => null, 'allocated_mw' => null, 'peak_mw' => null,
        ]);
        PortPoe::factory()->create(['consumption_mw' => 99999]);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeText('4.5 W')
            ->assertSeeText('Hallway access point')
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
        PortPoe::factory()->for($unknown)->create(['enabled' => null, 'consumption_mw' => 0, 'status' => null]);
        PortPoe::factory()->for($disabled)->create(['enabled' => false, 'consumption_mw' => 0, 'status' => null]);
        PortPoe::factory()->for($enabled)->create(['enabled' => true, 'consumption_mw' => 0, 'status' => 'off']);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.ports', ['device' => $device, 'view' => 'basic']))
            ->assertSee('aria-label="PoE enabled"', false)
            ->assertSee(route('device.port', ['device' => $device, 'port' => $enabled, 'view' => 'poe']))
            ->assertDontSee(route('device.port', ['device' => $device, 'port' => $disabled, 'view' => 'poe']))
            ->assertDontSee(route('device.port', ['device' => $device, 'port' => $unknown, 'view' => 'poe']));

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe']))
            ->assertSeeTextInOrder(['Idle enabled outlet', 'PoE enabled', 'Disabled outlet', 'PoE disabled', 'Unreported setting', 'PoE setting unknown']);

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'state' => 'disabled']))
            ->assertSeeText('Disabled outlet')
            ->assertDontSeeText('Idle enabled outlet')
            ->assertDontSeeText('Unreported setting')
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'state' => 'unknown']));

        $this->get(route('device.ports', ['device' => $device, 'view' => 'poe', 'state' => 'bogus']))
            ->assertSessionHasErrors('state');
    }

    public function testDeviceOverviewSummarizesItsActivePoePortsAndLinksToThePoeTab(): void
    {
        $device = Device::factory()->create();
        $drawing = Port::factory()->for($device)->create();
        $disabledPoe = Port::factory()->for($device)->create();
        $disabledPort = Port::factory()->for($device)->create(['disabled' => 1]);
        PortPoe::factory()->for($drawing)->create(['consumption_mw' => 2750, 'enabled' => true]);
        PortPoe::factory()->for($disabledPoe)->create(['consumption_mw' => 0, 'enabled' => false]);
        PortPoe::factory()->for($disabledPort)->create(['consumption_mw' => 30000, 'enabled' => true]);
        PortPoe::factory()->create(['consumption_mw' => 45000, 'enabled' => true]);

        $this->actingAs(User::factory()->read()->create(['enabled' => 1]))
            ->get(route('device.overview', ['device' => $device]))
            ->assertSee('href="' . route('device.ports', ['device' => $device, 'view' => 'poe']) . '"', false)
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'state' => 'enabled']))
            ->assertSee(route('device.ports', ['device' => $device, 'view' => 'poe', 'state' => 'disabled']))
            ->assertSeeTextInOrder(['2.75 W', 'PoE enabled', '1', 'PoE disabled', '1'])
            ->assertDontSeeText('PoE setting unknown');
    }

    public function testDeviceOverviewShowsPoeModesWithoutInventingAReading(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create();
        PortPoe::factory()->for($port)->create(['consumption_mw' => null, 'enabled' => true, 'status' => '48vh']);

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
            'POWER-ETHERNET-MIB::pethPsePortAdminEnable.2.3' => '2',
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
        $this->assertTrue($power[$catalyst->port_id]->enabled);
        $this->assertFalse($power[$fast->port_id]->enabled);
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
