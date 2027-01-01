<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use App\Models\Secret;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\PortDataSource;
use LibreNMS\Modules\LegacyPorts;
use LibreNMS\Modules\Ports;
use LibreNMS\OS;
use LibreNMS\OS\Bison;
use LibreNMS\OS\CxrTs;
use LibreNMS\OS\Edgeos;
use LibreNMS\OS\ExalinkFusion;
use LibreNMS\OS\Junos;
use LibreNMS\OS\MxNos;
use LibreNMS\OS\NokiaIsam;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\Ports\PortSample;
use LibreNMS\RRD\PortRrd;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Util\Module;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class PortsTest extends InMemoryDbTestCase
{
    /** Port 1 passed 32 bits, port 2 did not. */
    private const array IF_X_ENTRY = [
        'ifName.1' => 'eth1', 'ifName.2' => 'eth2',
        'ifHCInOctets.1' => '5000000000', 'ifHCInOctets.2' => '700',
        'ifHCOutOctets.1' => '6000000000', 'ifHCOutOctets.2' => '800',
        'ifHighSpeed.1' => '1000', 'ifHighSpeed.2' => '1000',
    ];

    public function testDumpAndCleanupAreScopedToTheDevice(): void
    {
        $module = new Ports;
        $device = Device::factory()->create();
        $other = Device::factory()->create();
        $other->ports()->create(['ifIndex' => 1]);
        $second = $device->ports()->create(['ifIndex' => 2]);
        DB::table('ports_statistics')->insert(['port_id' => $second->port_id, 'ifInDiscards' => 7]);
        $device->ports()->create(['ifIndex' => 1]);

        $dump = $module->dump($device, 'poller')['ports'];
        $this->assertEquals([1, 2], array_column($dump, 'ifIndex'));
        $this->assertNull($dump[0]['ifInDiscards']);
        $this->assertEquals(7, $dump[1]['ifInDiscards']);
        $this->assertArrayNotHasKey('port_id', $dump[1]);

        Rrd::partialMock()->shouldNotReceive('purge');
        $this->assertTrue($module->dataExists($device));
        $this->assertSame(2, $module->cleanup($device));
        $this->assertFalse($module->dataExists($device));
        $this->assertSame(0, $module->cleanup($device));
        $this->assertDatabaseCount('ports_statistics', 1);
        $this->discoverRows($device, [['ifIndex' => 2, 'ifName' => 'eth2', 'ifDescr' => 'Ethernet 2']]);
        $this->assertEquals(0, $second->fresh()->deleted);
        $this->assertTrue($module->dataExists($other));
    }

    public function testVersionTwoIsOptIn(): void
    {
        $default = Module::fromName('ports');
        $this->artisan('config:set', ['setting' => 'ports.version', 'value' => '2'])->assertExitCode(0);
        $optedIn = Module::fromName('ports');

        $this->assertInstanceOf(LegacyPorts::class, $default);
        $this->assertNotInstanceOf(LegacyPorts::class, $optedIn);
    }

    public function testDiscoveryReusesPortIdsAndOnlyRetiresAfterANonemptyInventory(): void
    {
        LibrenmsConfig::set('default_port_association_mode', 'ifName');
        $device = Device::factory()->create(['os' => 'generic']);
        $os = $this->os($device);
        $one = ['ifName' => 'eth1', 'ifDescr' => 'Ethernet one'];
        $two = ['ifName' => 'eth2', 'ifDescr' => 'Ethernet two'];
        $os->expects('discoverPorts')->times(4)->andReturn(
            $this->ports([['ifIndex' => 1] + $one, ['ifIndex' => 2] + $two]), new Collection, $this->ports([['ifIndex' => 2] + $one]), $this->ports([['ifIndex' => 2] + $one, ['ifIndex' => 1] + $two]),
        );
        $module = new Ports;
        $module->discover($os);
        $ids = $device->ports()->pluck('port_id', 'ifName');
        $device->setAttrib('ifName:eth1', '1');
        $device->ports()->whereKey($ids['eth1'])->update(['ifAlias' => 'Local alias']);
        $module->discover($os);
        $this->assertEquals(0, $device->ports()->sum('deleted'));
        $module->discover($os);
        $this->assertDatabaseHas('ports', ['port_id' => $ids['eth1'], 'ifIndex' => 2, 'deleted' => 0, 'ifAlias' => 'Local alias']);
        $this->assertDatabaseHas('ports', ['port_id' => $ids['eth2'], 'deleted' => 1]);
        $module->discover($os);
        $this->assertDatabaseHas('ports', ['port_id' => $ids['eth2'], 'ifIndex' => 1, 'deleted' => 0]);
        $this->assertEquals(2, $device->ports()->count());
    }

    public function testAnInventoryWithoutAUsableIdentityRetiresNothing(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1']);

        $this->discoverRows($device, [['ifIndex' => 7, 'ifAlias' => '  ']]);

        $this->assertDatabaseHas('ports', ['port_id' => $port->port_id, 'deleted' => 0]);
    }

    public function testDiscoverySkipsPortsExcludedByTheGlobalAndOsSettings(): void
    {
        LibrenmsConfig::set('ports.exclude.ifDescr', ['global']);
        LibrenmsConfig::set('os.generic.ports', ['exclude' => ['ifName' => ['drop']]]);
        $device = Device::factory()->create(['os' => 'generic']);

        $this->discoverRows($device, [
            ['ifIndex' => 1, 'ifDescr' => 'global 1'],
            ['ifIndex' => 2, 'ifDescr' => 'eth2', 'ifName' => 'drop2'],
            ['ifIndex' => 3, 'ifDescr' => 'eth3', 'ifName' => 'eth3'],
        ]);

        $this->assertSame(['eth3'], $device->ports()->pluck('ifDescr')->all());
    }

    public function testUnmappablePortsAreSkippedWhenConfigured(): void
    {
        LibrenmsConfig::set('default_port_association_mode', 'ifName');
        LibrenmsConfig::set('ports.exclude.unmappable', true);
        LibrenmsConfig::set('os.generic.ports.exclude.empty_ifDescr', false);
        $device = Device::factory()->create(['os' => 'generic']);

        $this->discoverRows($device, [['ifIndex' => 1, 'ifName' => 'eth1'], ['ifIndex' => 2, 'ifAlias' => 'No name']]);

        $this->assertSame(['eth1'], $device->ports()->pluck('ifName')->all());
    }

    public function testDiscoveryKeepsTheLivePortWhenItsIndexMovesAndARetiredPortSharesItsName(): void
    {
        LibrenmsConfig::set('default_port_association_mode', 'ifName');
        $device = Device::factory()->create(['os' => 'generic']);
        $identity = ['ifName' => 'eth1', 'ifDescr' => 'Ethernet one'];
        $live = $device->ports()->create(['ifIndex' => 1] + $identity);
        $retired = $device->ports()->create(['ifIndex' => 2, 'deleted' => true] + $identity);

        $this->discoverRows($device, [['ifIndex' => 3] + $identity]);

        $this->assertDatabaseHas('ports', ['port_id' => $live->port_id, 'ifIndex' => 3, 'deleted' => 0]);
        $this->assertDatabaseHas('ports', ['port_id' => $retired->port_id, 'ifIndex' => 2, 'deleted' => 1]);
        $this->assertDatabaseCount('ports', 2);
    }

    public function testPollingUsesExistingPortsAndProducesConsecutiveCounterSamples(): void
    {
        $this->freezeTime();
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('ifName:eth1', 'Transit: Example [10G]');
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1']);
        $other = $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth2', 'disabled' => 1]);
        $row = ['ifName' => 'eth1', 'ifDescr' => 'uplink', 'ifSpeed' => 4294967295, 'ifHighSpeed' => 10000, 'ifDuplex' => 'fullDuplex',
            'ifPhysAddress' => '00 01 02 03 04 05', 'ifOperStatus' => 'up', 'ifHCInOctets' => '0', 'ifInOctets' => '0', 'ifInDiscards' => '0'];
        $os = $this->os($device);
        $this->discoverRows($device, [['ifIndex' => 1] + $row, ['ifIndex' => 2, 'ifName' => 'eth2', 'ifDescr' => 'eth2']]);
        $this->assertEquals(10000000000, $port->fresh()->ifSpeed);
        $this->assertSame('fullDuplex', $port->fresh()->ifDuplex);
        // Polling updates the link speed. Other link properties wait for discovery.
        $row['ifHighSpeed'] = 100;
        $row['ifDuplex'] = 'halfDuplex';
        $os->expects('pollPorts')->with(Mockery::on(fn ($ports): bool => $ports->keys()->all() === [1]))->times(4)->andReturn(
            $this->samples([['ifIndex' => 1] + $row]), $this->samples([['ifIndex' => 1, 'ifHCInOctets' => '900', 'ifInOctets' => '9999', 'ifInDiscards' => '6'] + $row]),
            $this->samples([['ifIndex' => 1, 'ifHCInOctets' => '900', 'ifInOctets' => '9999', 'ifInDiscards' => '6'] + $row]), $this->samples([['ifIndex' => 1] + $row]),
        );
        $values = [];
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->times(4)->andReturnUsing(function ($device, $name, $tags, $fields) use (&$values, $port): void {
            $this->assertSame('ports', $name);
            $this->assertSame('port-id' . $port->port_id, $tags['rrd_name']);
            $values[] = $fields['INOCTETS'];
        });
        $module = new Ports;
        $module->poll($os, $store);
        $this->assertNull($port->fresh()->ifInOctets_rate);
        $this->assertEquals(100000000, $port->fresh()->ifSpeed);
        $this->assertEquals(10000000000, $port->fresh()->ifSpeed_prev);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $port->refresh();
        $this->assertEquals(3, $port->ifInOctets_rate);
        $this->assertEquals(6, $port->statistics?->ifInDiscards_delta);
        $this->assertEquals(100000000, $port->ifSpeed_prev);
        $this->assertSame('000102030405', $port->getRawOriginal('ifPhysAddress'));
        $this->assertSame('transit', $port->port_descr_type);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals(0, $port->fresh()->ifInOctets_rate);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals(0, $port->fresh()->ifInOctets_delta);
        $this->assertSame(['0', '900', '900', '0'], $values);
        $this->assertNull($other->fresh()->poll_time);
        $this->assertSame('fullDuplex', $port->fresh()->ifDuplex);
        $this->discoverRows($device, [['ifIndex' => 1] + $row]);
        $this->assertEquals(100000000, $port->fresh()->ifSpeed);
        $this->assertSame('halfDuplex', $port->fresh()->ifDuplex);
    }

    public function testStatusOnlyPollKeepsTheCounterBaseline(): void
    {
        $this->freezeTime();
        $device = Device::factory()->create();
        $port = $device->ports()->create(['ifIndex' => 1]);
        $os = $this->os($device);
        $os->expects('pollPorts')->times(3)->andReturn(
            $this->samples([['ifIndex' => 1, 'ifHCInOctets' => '0']]),
            $this->samples([['ifIndex' => 1, 'ifOperStatus' => 'down', 'ifInOctets' => 'unknown']]),
            $this->samples([['ifIndex' => 1, 'ifHCInOctets' => '1200']]),
        );
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->twice();
        $module = new Ports;
        $module->poll($os, $store);
        $baseline = $port->fresh()->poll_time;
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals($baseline, $port->fresh()->poll_time);
        $this->assertSame('down', $port->fresh()->ifOperStatus->value);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals(2, $port->fresh()->ifInOctets_rate);
    }

    public function testNokiaIsamMergesIhubPortsDuringDiscoveryAndPolling(): void
    {
        LibrenmsConfig::set('os.nokia-isam.ports.ifXTable.unsupported_columns', ['ifHCOutOctets']);
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $knownPort = $device->ports()->create(['ifIndex' => 7]);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port', 'IF-MIB::ifMtu.7' => '1500', 'IF-MIB::ifAdminStatus.7' => 'up'],
            'ITF-MIB-EXT::asamIfExtCustomerTable' => ['ITF-MIB-EXT::asamIfExtCustomerId.7' => 'Customer 7'],
        ], ['IF-MIB::ifHCOutOctets' => 'Error in packet: genError'], ['ihub' => [
            'IF-MIB::ifTable' => [
                'IF-MIB::ifType.7' => 'ethernetCsmacd', 'IF-MIB::ifType.11' => 'ethernetCsmacd',
                'IF-MIB::ifDescr.7' => 'Ihub port', 'IF-MIB::ifDescr.11' => 'Ihub-only port',
                'IF-MIB::ifInOctets.7' => '12',
            ],
            'IF-MIB::ifXTable' => ['IF-MIB::ifHCInOctets.7' => '01 02', 'IF-MIB::ifHCOutOctets.7' => '03 04'],
        ]]);

        $inventory = $os->discoverPorts();
        // Hex ifHCInOctets was decoded before column detection, so 32-bit ifInOctets is not recorded for polling.
        $this->assertSame('ifDescr,ifHCInOctets', $device->getAttrib('ports_if_mib_ihub_columns'));
        $this->assertSame('2', $device->getAttrib('ports_if_mib_ihub_interfaces'));
        $samples = $os->pollPorts(collect([7 => $knownPort]));

        $this->assertSame([7 => 'Ihub port', 11 => 'Ihub-only port'], $inventory->pluck('ifDescr', 'ifIndex')->all());
        $this->assertSame(1500, $inventory[7]->ifMtu);
        $this->assertSame('Customer 7', $inventory[7]->ifAlias);
        $this->assertSame(IfOperStatus::Up, $samples[7]->ifAdminStatus);
        $this->assertSame('258', $samples[7]->counters['ifInOctets']);
    }

    public function testNokiaIsamWithoutAnIhubContextKeepsItsPorts(): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice(['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port', 'IF-MIB::ifInOctets.7' => '42']]);

        $inventory = $os->discoverPorts();

        // Polling skips the absent ihub context and customer alias walk when not associating by ifAlias.
        $this->fakeDevice(
            ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port', 'IF-MIB::ifInOctets.7' => '42']],
            ['ITF-MIB-EXT::asamIfExtCustomerId' => 'Should not be walked during polling'],
            [
                'ihub' => ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Should not be queried', 'IF-MIB::ifInOctets.7' => '999']],
                'shub' => ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Should not be queried', 'IF-MIB::ifInOctets.7' => '999']],
            ],
        );
        $samples = $os->pollPorts($inventory);

        $this->assertSame([7 => 'Primary port'], $inventory->pluck('ifDescr', 'ifIndex')->all());
        $this->assertSame('42', $samples[7]->counters['ifInOctets']);
    }

    #[DataProvider('missingIhub')]
    public function testNokiaIsamReadsTheShubWhenThereIsNoIhub(?string $ihub): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $primary = ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port']];
        $shub = ['IF-MIB::ifTable' => ['IF-MIB::ifType.11' => 'ethernetCsmacd', 'IF-MIB::ifDescr.11' => 'Shub port', 'IF-MIB::ifInOctets.11' => '42']];
        $this->fakeDevice($primary, [], array_filter(['ihub' => $ihub, 'shub' => $shub]));

        $inventory = $os->discoverPorts();
        $this->assertSame([7 => 'Primary port', 11 => 'Shub port'], $inventory->pluck('ifDescr', 'ifIndex')->all());

        // Polling asks only the shub.
        $this->fakeDevice($primary, [], ['ihub' => ['IF-MIB::ifTable' => ['IF-MIB::ifInOctets.11' => '999']], 'shub' => $shub]);
        $samples = $os->pollPorts($inventory);

        $this->assertSame('42', $samples[11]->counters['ifInOctets']);
    }

    public function testNokiaIsamDiscoveryStopsWhenTheHubStopsAnswering(): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice(
            ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port']],
            ['IF-MIB::ifMtu' => 'Timeout: No Response from udp:127.0.0.1:161'],
            ['ihub' => ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.11' => 'Ihub port', 'IF-MIB::ifMtu.11' => '1500']]],
        );

        $this->assertThrows(fn () => $os->discoverPorts(), DataSourceUnavailable::class);
    }

    #[DataProvider('hubs')]
    public function testNokiaIsamKeepsPollingAHubThatTimedOutInDiscovery(string $hub): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $primary = ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port', 'IF-MIB::ifInOctets.7' => '7']];
        $contexts = [$hub => ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.11' => 'Hub port', 'IF-MIB::ifInOctets.11' => '42']]];
        $this->fakeDevice($primary, contexts: $contexts);
        $inventory = $os->discoverPorts();

        // The ports module keeps its ports on this exception.
        $this->fakeDevice($primary);
        $this->assertThrows(fn () => $os->discoverPorts(), DataSourceUnavailable::class);

        $this->fakeDevice($primary, contexts: $contexts);
        $samples = $os->pollPorts($inventory);

        $this->assertSame('7', $samples[7]->counters['ifInOctets']);
        $this->assertSame('42', $samples[11]->counters['ifInOctets']);
    }

    /** @return array<string, array{string}> */
    public static function hubs(): array
    {
        return ['ihub' => ['ihub'], 'shub' => ['shub']];
    }

    #[DataProvider('undiscoveredIhub')]
    public function testNokiaIsamPollsBeforeTheHubIsDiscovered(array|string $ihub, array $expected): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        // One value per request makes polling walk, which fails on a rejected context.
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['max_oid' => 1]])]));
        $ports = collect([7, 11])->mapWithKeys(fn (int $ifIndex): array => [$ifIndex => $device->ports()->create(['ifIndex' => $ifIndex])]);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice(['IF-MIB::ifTable' => ['IF-MIB::ifInOctets.7' => '7']], contexts: ['ihub' => $ihub]);

        $counters = collect($os->pollPorts($ports))->map(fn ($sample) => $sample->counters['ifInOctets'] ?? null)->filter()->all();

        $this->assertSame($expected, $counters);
    }

    /** @return array<string, array{array<string, array<string, string>>|string, array<int, string>}> */
    public static function undiscoveredIhub(): array
    {
        return [
            'has the ihub' => [['IF-MIB::ifTable' => ['IF-MIB::ifInOctets.11' => '42']], [7 => '7', 11 => '42']],
            'SNMPv3 rejects the context' => ['Bad context specified', [7 => '7']],
        ];
    }

    public function testNokiaIsamRemovesThePortsOfAHubThatIsGone(): void
    {
        $device = Device::factory()->create(['os' => 'nokia-isam']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(NokiaIsam::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $primary = ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Primary port']];
        $this->fakeDevice($primary, contexts: ['ihub' => ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.11' => 'Ihub port']]]);
        $this->assertSame([7, 11], $os->discoverPorts()->keys()->all());

        $this->fakeDevice($primary, contexts: ['ihub' => 'Bad context specified', 'shub' => 'Bad context specified']);

        $this->assertSame([7], $os->discoverPorts()->keys()->all());
    }

    /** @return array<string, array{?string}> */
    public static function missingIhub(): array
    {
        return [
            'SNMPv2c times out' => [null],
            'SNMPv3 rejects the context' => ['Bad context specified'],
        ];
    }

    public function testPollingStopsAskingADeviceThatTimesOut(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        DeviceCache::setPrimary($device->device_id);
        foreach ([1, 2, 3] as $index) {
            $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index"]);
        }
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $requests = new \ArrayObject;
        $timeout = function () use ($requests): SnmpResponse {
            $requests->append(true);

            return new SnmpResponse([], 'Timeout: No Response from udp:127.0.0.1:161', 1);
        };
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('walk')->andReturnUsing($timeout);
        $backend->allows('get')->andReturnUsing($timeout);

        foreach (['false', 'true'] as $selected) {
            $device->setAttrib('selected_ports', $selected);
            $requests->exchangeArray([]);
            try {
                $os->pollPorts($device->ports->keyBy('ifIndex'));
                $this->fail('A poll without answers must fail.');
            } catch (DataSourceUnavailable) {
            }
            $this->assertCount(1, $requests, "selected_ports: $selected");
        }
    }

    public function testADeviceThatDoesNotAnswerKeepsItsPorts(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        DeviceCache::setPrimary($device->device_id);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true])]));
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one']);
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('dataSource')->with(PollingMethodType::Snmp, PortDataSource::class)->andReturn($os);
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('walk')->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:127.0.0.1:161', 1));
        $backend->allows('get')->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:127.0.0.1:161', 1));
        $store = Mockery::mock(DataStorageInterface::class);
        $store->shouldNotReceive('put');

        $module = new Ports;
        $module->discover($os);
        $module->poll($os, $store);

        $this->assertDatabaseHas('ports', ['port_id' => $port->port_id, 'deleted' => false, 'poll_time' => null]);
    }

    /**
     * @param  array<string, string>  $answered  The ifXEntry values received before the walk timed out
     */
    #[DataProvider('interruptedIfXEntryWalks')]
    public function testLegacyPollingSkipsAPollWhenTheIfXEntryWalkTimesOut(array $answered): void
    {
        $device = $this->legacyDevice();
        $counters = $this->pollLegacyPorts($device, self::IF_X_ENTRY);
        $polled = $device->ports()->toBase()->get()->all();

        $this->assertSame([['5000000000', '6000000000'], ['700', '800']], $counters);

        $this->travel(300)->seconds();
        $this->assertSame([], $this->pollLegacyPorts($device, $answered, 'Timeout: No Response from udp:127.0.0.1:161'));
        $this->assertEquals($polled, $device->ports()->toBase()->get()->all());

        $this->travel(300)->seconds();
        $this->assertSame($counters, $this->pollLegacyPorts($device, self::IF_X_ENTRY));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function interruptedIfXEntryWalks(): array
    {
        return [
            'no answer' => [[]],
            'timed out between the in and out counters' => [array_slice(self::IF_X_ENTRY, 0, 4)],
            'timed out after the 64-bit counters' => [array_slice(self::IF_X_ENTRY, 0, 6)],
        ];
    }

    public function testLegacyPollingUsesIfEntryForADeviceWithout64BitCounters(): void
    {
        $device = $this->legacyDevice();

        $this->assertSame([['705032704', '1705032704'], ['700', '800']], $this->pollLegacyPorts($device, []));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $hardware
     * @param  list<string>  $broken  The columns the device fails to return
     */
    #[DataProvider('ifXTableSettings')]
    public function testIfXTableSettingsAvoidColumnsTheDeviceFailsToReturn(array $columns, array $hardware, array $broken): void
    {
        LibrenmsConfig::set('os.generic.ports.ifXTable', ['unsupported_columns' => $columns, 'broken_hardware' => $hardware]);
        $device = Device::factory()->create(['os' => 'generic', 'hardware' => 'Example 100']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'Ethernet 7', 'IF-MIB::ifSpeed.7' => '100000000', 'IF-MIB::ifInOctets.7' => '42'],
            'IF-MIB::ifXTable' => ['IF-MIB::ifName.7' => 'eth7', 'IF-MIB::ifAlias.7' => 'Uplink', 'IF-MIB::ifHighSpeed.7' => '1000', 'IF-MIB::ifHCInOctets.7' => '4200'],
        ], array_fill_keys(array_map(fn (string $column): string => "IF-MIB::$column", $broken), 'Error in packet: genError'));

        $ports = $os->discoverPorts();
        $samples = $os->pollPorts($ports);

        $this->assertSame('eth7', $ports[7]->ifName);
        $this->assertSame(in_array('ifAlias', $broken, true) ? null : 'Uplink', $ports[7]->ifAlias);
        $this->assertSame(in_array('ifHighSpeed', $broken, true) ? 100000000 : 1000000000, $ports[7]->ifSpeed);
        $this->assertSame('42', $samples[7]->counters['ifInOctets']);
    }

    /** @return array<string, array{list<string>, list<string>, list<string>}> */
    public static function ifXTableSettings(): array
    {
        return [
            'column exclusion' => [['ifHCInOctets'], [], ['ifHCInOctets']],
            'broken hardware' => [[], ['example 100'], ['ifHighSpeed', 'ifHCInOctets']],
            'other hardware' => [['ifHCInOctets'], ['example 200'], ['ifHCInOctets']],
            'broken hardware and a column exclusion' => [['ifAlias'], ['example 100'], ['ifAlias', 'ifHighSpeed', 'ifHCInOctets']],
        ];
    }

    public function testPollingAirosOmitsNamesTheDeviceDoesNotReport(): void
    {
        $device = Device::factory()->create(['os' => 'airos']);
        DeviceCache::setPrimary($device->device_id);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['version' => 'v1'],
        ])]));
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $timeout = "Error in packet\nReason: (noSuchName) There is no such variable name in this MIB.\nTimeout: No Response from udp:127.0.0.1:161";
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'lo', 'IF-MIB::ifOperStatus.1' => 'up', 'IF-MIB::ifInOctets.1' => '8771'],
            'IF-MIB::ifXTable' => [],
        ], ['IF-MIB::ifName' => $timeout, 'IF-MIB::ifAlias' => $timeout, 'IF-MIB::ifHighSpeed' => $timeout]);

        $samples = $os->pollPorts($os->discoverPorts());

        $this->assertSame('8771', $samples[1]->counters['ifInOctets']);
    }

    public function testSelectedPollingSetForTheDeviceOrOsNeverWalks(): void
    {
        $device = Device::factory()->create(['os' => 'exa']);
        DeviceCache::setPrimary($device->device_id);
        foreach (range(1, 20) as $index) {
            $device->ports()->create(['ifIndex' => $index, 'ifName' => "Ethport 1/g$index"]);
        }
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->shouldNotReceive('walk');
        $backend->allows('get')->andReturnUsing(fn (string $target, array $oids): SnmpResponse => new SnmpResponse(array_fill_keys(
            array_filter($oids, fn (string $oid): bool => str_starts_with($oid, 'IF-MIB::ifInOctets.')), '42',
        )));

        LibrenmsConfig::set('os.exa.ports.selected_polling', true);
        $this->assertSame('42', $os->pollPorts($device->ports->keyBy('ifIndex'))[20]->counters['ifInOctets']);

        LibrenmsConfig::set('os.exa.ports.selected_polling', false);
        $device->setAttrib('selected_ports', 'true');
        $this->assertSame('42', $os->pollPorts($device->ports->keyBy('ifIndex'))[20]->counters['ifInOctets']);
    }

    public function testFailedMetadataWalkDoesNotBlockDiscovery(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        DeviceCache::setPrimary($device->device_id);
        $port = $device->ports()->create(['ifIndex' => 7, 'ifName' => 'eth7', 'ifVlan' => '10', 'ifDuplex' => 'fullDuplex']);
        $os = Mockery::mock(OS::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('dataSource')->andReturn($os);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true])]));
        $this->fakeDevice(
            ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.7' => 'eth7', 'IF-MIB::ifInOctets.7' => '42']],
            ['Q-BRIDGE-MIB::dot1qPvid' => 'Error in packet: genError', 'EtherLike-MIB::dot3StatsDuplexStatus' => 'Error in packet: genError'],
        );

        new Ports()->discover($os);

        $this->assertDatabaseHas('ports', ['port_id' => $port->port_id, 'ifDescr' => 'eth7', 'ifVlan' => '10', 'ifDuplex' => 'fullDuplex', 'deleted' => 0]);
    }

    public function testEdgeosEndlessDescriptionWalkDoesNotBlockPorts(): void
    {
        LibrenmsConfig::set('snmp.max_oid', 1); // poll with walks
        $device = Device::factory()->create(['os' => 'edgeos']);
        DeviceCache::setPrimary($device->device_id);
        $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth0', 'ifAlias' => 'old']);
        $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth1', 'ifAlias' => 'uplink']);
        $os = Mockery::mock(Edgeos::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('dataSource')->andReturn($os);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true])]));
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'eth0', 'IF-MIB::ifDescr.2' => 'eth1'],
            'IF-MIB::ifXTable' => [
                'IF-MIB::ifName.1' => 'eth0', 'IF-MIB::ifName.2' => 'eth1',
                'IF-MIB::ifHCInOctets.1' => '500', 'IF-MIB::ifHCInOctets.2' => '600',
                'IF-MIB::ifAlias.1' => 'new',
            ],
        ], ['IF-MIB::ifAlias' => "Error: OID not increasing: IF-MIB::ifAlias[1]\n >= IF-MIB::ifAlias[1]"]);

        new Ports()->discover($os);
        $ports = $device->ports()->isValid()->get()->keyBy('ifIndex');
        $samples = $os->pollPorts($ports);

        $this->assertSame([1 => 'new', 2 => 'uplink'], $ports->pluck('ifAlias', 'ifIndex')->all());
        $this->assertSame(['500', '600'], [$samples[1]->counters['ifInOctets'], $samples[2]->counters['ifInOctets']]);

        $otherOs = Mockery::mock(OS::class)->makePartial();
        $otherOs->allows('getDevice')->andReturn($device);
        $this->expectException(SnmpException::class);
        $otherOs->discoverPorts();
    }

    public function testCxrRetainsPortsAfterAnInterruptedWalkAndSyncsAfterAnEmptyWalk(): void
    {
        $device = Device::factory()->create(['os' => 'cxr-ts']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(CxrTs::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('cxr-ts');
        $os->allows('dataSource')->with(PollingMethodType::Snmp, PortDataSource::class)->andReturn($os);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true])]));
        $serial = $device->ports()->create(['ifIndex' => 1001, 'ifName' => 'Serial1']);
        $ethernet = $device->ports()->create(['ifIndex' => 1, 'ifDescr' => 'eth1']);
        $interfaces = ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'Ethernet 1']];
        $this->fakeDevice($interfaces, ['CXR-TS-MIB::portTable' => 'Error: OID not increasing: baudRate.2']);
        $module = new Ports;

        try {
            $module->discover($os);
            $this->fail('An interrupted serial walk must abort ports discovery.');
        } catch (SnmpException $snmpException) {
            $this->assertStringContainsString('OID not increasing', $snmpException->getMessage());
        }
        $this->assertDatabaseHas('ports', ['port_id' => $serial->port_id, 'deleted' => false]);
        $this->assertDatabaseHas('ports', ['port_id' => $ethernet->port_id, 'ifDescr' => 'eth1']);
        $this->assertDatabaseCount('ports', 2);

        $this->fakeDevice($interfaces);
        $module->discover($os);

        $this->assertDatabaseHas('ports', ['port_id' => $serial->port_id, 'deleted' => true]);
        $this->assertDatabaseHas('ports', ['port_id' => $ethernet->port_id, 'ifDescr' => 'Ethernet 1']);
    }

    public function testPortsSharingANameKeepTheirOwnAliasWhenNoneIsReported(): void
    {
        $device = Device::factory()->create();
        $rows = [
            ['ifIndex' => 1001, 'ifName' => '0', 'ifDescr' => 'uplink'],
            ['ifIndex' => 1002, 'ifName' => '0', 'ifDescr' => 'pppoe_712'],
        ];
        $this->discoverRows($device, $rows);
        $this->discoverRows($device, $rows);

        $this->assertSame([1001 => 'uplink', 1002 => 'pppoe_712'], $device->ports()->orderBy('ifIndex')->pluck('ifAlias', 'ifIndex')->all());
    }

    public function testAZeroSpeedIsUnknownAndKeepsTheStoredSpeed(): void
    {
        $device = Device::factory()->create();
        $this->discoverRows($device, [
            ['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifSpeed' => 0, 'ifHighSpeed' => 0],
            ['ifIndex' => 2, 'ifName' => 'eth2', 'ifDescr' => 'Ethernet two', 'ifHighSpeed' => 1000],
        ]);
        $this->discoverRows($device, [
            ['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifSpeed' => 0, 'ifHighSpeed' => 0],
            ['ifIndex' => 2, 'ifName' => 'eth2', 'ifDescr' => 'Ethernet two', 'ifSpeed' => 0, 'ifHighSpeed' => 0],
        ]);

        $this->assertEquals([1 => null, 2 => 1000000000], $device->ports()->orderBy('ifIndex')->pluck('ifSpeed', 'ifIndex')->all());
        $this->assertFalse($device->eventlogs()->where('message', 'like', 'ifSpeed:%')->exists());
    }

    public function testDiscoveryTunesASpeedIncrease(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('ifName_tune:eth1', 'true');
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifSpeed' => 100000000]);
        $row = ['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifSpeed' => 1000000000];
        Rrd::partialMock()->expects('tune')->once()->with(Mockery::any(), PortRrd::tuneLimits(1000000000))->andReturn(true);

        $this->discoverRows($device, [$row]);
        $this->discoverRows($device, [$row]);
        $this->discoverRows($device, [['ifSpeed' => 10000000] + $row]);

        $this->assertEquals(10000000, $port->fresh()->ifSpeed);
        $this->assertNull($port->fresh()->ifSpeed_prev);
    }

    public function testPollingKeepsThePreviousSpeedForOnePollAndTunesIncreases(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('ifName_tune:eth1', 'true');
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1', 'ifSpeed' => 100000000, 'poll_time' => now()->timestamp - 300]);
        $os = $this->os($device);
        $os->expects('pollPorts')->times(3)->andReturn(
            $this->samples([['ifIndex' => 1, 'ifSpeed' => 1000000000, 'ifInOctets' => 12]]),
            $this->samples([['ifIndex' => 1, 'ifSpeed' => 1000000000, 'ifInOctets' => 42]]),
            $this->samples([['ifIndex' => 1, 'ifSpeed' => 100000000, 'ifInOctets' => 72]]),
        );
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->times(3);
        Rrd::partialMock()->expects('tune')->once()->with(Mockery::any(), PortRrd::tuneLimits(1000000000))->andReturn(true);
        $module = new Ports;

        $module->poll($os, $store);
        $this->assertEquals(1000000000, $port->fresh()->ifSpeed);
        $this->assertEquals(100000000, $port->fresh()->ifSpeed_prev);
        $this->assertDatabaseHas('eventlog', ['reference' => $port->port_id, 'message' => 'ifSpeed: 100000000 -> 1000000000']);

        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals(1000000000, $port->fresh()->ifSpeed_prev);

        // A decrease is visible to alerts for one poll but needs no tuning.
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $this->assertEquals(100000000, $port->fresh()->ifSpeed);
        $this->assertEquals(1000000000, $port->fresh()->ifSpeed_prev);
    }

    public function testTheFirstCounterSampleTunesANewPort(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('ifName_tune:eth1', 'true');
        $this->discoverRows($device, [['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifSpeed' => 100000000]]);
        $os = $this->os($device);
        $os->expects('pollPorts')->twice()->andReturn($this->samples([['ifIndex' => 1, 'ifInOctets' => 12]]), $this->samples([['ifIndex' => 1, 'ifInOctets' => 42]]));
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->twice();
        Rrd::partialMock()->expects('tune')->once()->with(Mockery::any(), PortRrd::tuneLimits(100000000))->andReturn(true);
        $module = new Ports;

        $module->poll($os, $store);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
    }

    public function testAPortDeletedDuringPollingIsNotInsertedAgain(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1']);
        $kept = $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth2']);
        $os = $this->os($device);
        $os->expects('pollPorts')->andReturnUsing(function () use ($port): array {
            $port->delete();

            return $this->samples([['ifIndex' => 1, 'ifInOctets' => 42], ['ifIndex' => 2, 'ifInOctets' => 7]]);
        });
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->once();

        new Ports()->poll($os, $store);

        $this->assertDatabaseMissing('ports', ['port_id' => $port->port_id]);
        $this->assertDatabaseMissing('ports_statistics', ['port_id' => $port->port_id]);
        $this->assertDatabaseHas('ports', ['port_id' => $kept->port_id, 'ifInOctets' => 7]);
        $this->assertDatabaseCount('ports', 1);
    }

    public function testPollingQueriesDoNotGrowWithThePortCount(): void
    {
        $this->assertSame($this->countPollQueries(2), $this->countPollQueries(20));
    }

    public function testRegularAndSelectedPollingReadTheSameRecordedCounters(): void
    {
        $this->requireSnmpsim();
        $this->freezeTime();
        $os = $this->recordedDevice('ios', 'ios');
        $device = $os->getDevice();
        $module = new Ports;
        $drops = [];
        $store = Mockery::mock(DataStorageInterface::class);
        $store->allows('put')->andReturnUsing(function ($device, $name, $tags) use (&$drops): void {
            if ($name === 'drops') {
                $drops[] = $tags['rrd_name'];
            }
        });
        $module->discover($os);
        $module->poll($os, $store);
        $this->assertNotEmpty($drops);
        // Polling must compute the same speed as discovery.
        $this->assertFalse($device->eventlogs()->where('message', 'like', 'ifSpeed:%')->exists());
        $this->travel(300)->seconds();
        $device->ports()->where('ifIndex', '!=', 10115)->update(['disabled' => true]);
        $port = $device->ports()->isValid()->sole();
        $module->poll($os, $store);
        $port->refresh();
        $this->assertEquals(55615, $port->ifInErrors);
        $this->assertEquals(967052294378, $port->ifInOctets);

        $this->travel(300)->seconds();
        $device->setAttrib('selected_ports', 'true');
        $down = $device->ports()->where('ifIndex', 65)->sole();
        $lastSample = now()->timestamp - 300;
        $down->update([
            'disabled' => false, 'ifAdminStatus' => 'down', 'ifOperStatus' => 'down',
            'ifLastChange' => 1, 'poll_time' => $lastSample,
        ]);
        $previous = count($drops);
        $module->poll($os, $store);
        $this->assertSame([Rrd::portName($port->port_id, 'cie')], array_slice($drops, $previous));
        $this->assertEquals($port->ifInOctets, $port->fresh()->ifInOctets);
        $this->assertEquals(55615, $port->fresh()->ifInErrors);
        $this->assertEquals(300, $port->fresh()->poll_period);
        $down->refresh();
        $this->assertEquals(4525, $down->ifLastChange);
        $this->assertEquals($lastSample, $down->poll_time);
    }

    public function testAirfiberLtuUsesCumulativePacketCounters(): void
    {
        $this->requireSnmpsim();
        $os = $this->recordedDevice('airos-af-ltu', 'airos-af-ltu_1.4.0');
        $device = $os->getDevice();
        $this->discoverRows($device, $os->discoverPorts());
        $ports = $device->ports()->where('ifIndex', 2)->get()->keyBy('ifIndex');

        $samples = $os->pollPorts($ports);

        $this->assertSame(IfOperStatus::Up, $samples[2]->ifOperStatus);
        $this->assertSame('22098571397723', $samples[2]->counters['ifInOctets']);
        $this->assertSame('1386480001277', $samples[2]->counters['ifOutOctets']);
        $this->assertSame('0', $samples[2]->counters['ifInUcastPkts']);
        $this->assertSame('6', $samples[2]->counters['ifOutUcastPkts']);
    }

    public function testPortsWritesInterfaceCountersAndCiscoDrops(): void
    {
        $device = Device::factory()->create();
        $port = $device->ports()->create(['ifIndex' => 1, 'ifType' => 'ethernetCsmacd', 'ifName' => 'eth1']);
        $os = $this->os($device);
        $drops = ['InRuntsErrs' => '0', 'InputQueueDrops' => '5'];
        $sample = new PortSample;
        $sample->counters['ifInOctets'] = '42';
        $sample->drops = $drops;
        $os->expects('pollPorts')->andReturn([1 => $sample]);
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->with($device, 'ports', Mockery::any(), Mockery::on(fn ($fields): bool => $fields['INOCTETS'] === '42'));
        $store->expects('put')->with($device, 'drops', Mockery::on(fn ($tags): bool => $tags['rrd_name'] === Rrd::portName($port->port_id, 'cie')), $drops);

        new Ports()->poll($os, $store);
    }

    public function testSparseHighCapacityColumnUsesThe32BitCounterForMissingOrZeroInterfaces(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        DeviceCache::setPrimary($device->device_id);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['port_association_mode' => 'ifIndex'],
        ])]));
        foreach ([1, 2, 3, 4] as $index) {
            $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index"]);
        }
        $os = Mockery::mock(OS::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('generic');
        $this->fakeDevice([
            'IF-MIB::ifTable' => [
                'IF-MIB::ifOperStatus.1' => 'up', 'IF-MIB::ifOperStatus.2' => 'up', 'IF-MIB::ifOperStatus.3' => 'up', 'IF-MIB::ifOperStatus.4' => 'up',
                'IF-MIB::ifInOctets.1' => '0', 'IF-MIB::ifInOctets.2' => '42', 'IF-MIB::ifInOctets.3' => '25', 'IF-MIB::ifInOctets.4' => '0',
            ],
            'IF-MIB::ifXTable' => ['IF-MIB::ifHCInOctets.1' => '100', 'IF-MIB::ifHCInOctets.3' => '0', 'IF-MIB::ifHCInOctets.4' => '0'],
        ]);
        $os->discoverPorts();
        $samples = $os->pollPorts($device->ports->keyBy('ifIndex'));
        $this->assertSame('100', $samples[1]->counters['ifInOctets']);
        $this->assertSame('42', $samples[2]->counters['ifInOctets']);
        $this->assertSame('25', $samples[3]->counters['ifInOctets']);
        $this->assertSame('0', $samples[4]->counters['ifInOctets']);
    }

    public function testJunosSkipsVirtualChassisPortTableWhenNoVcpPortsWereDiscovered(): void
    {
        $device = Device::factory()->create(['os' => 'junos']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(Junos::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $eth = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'ge-0/0/0', 'ifType' => 'ethernetCsmacd']);

        // Standalone device: polling skips the VC port table walk.
        $this->fakeDevice(
            ['IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'ge-0/0/0', 'IF-MIB::ifInOctets.1' => '50']],
            ['JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortTable' => 'Should not be walked without vcp ports'],
        );
        $samples = $os->pollPorts(collect([1 => $eth]));
        $this->assertSame('50', $samples[1]->counters['ifInOctets']);

        // Virtual chassis: polling walks the VC port table when a vcp port exists.
        $vcp = $device->ports()->create(['ifIndex' => 10000001, 'ifName' => 'fpc0.vcp-255/0/1', 'ifType' => 'vcp']);
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'ge-0/0/0', 'IF-MIB::ifInOctets.1' => '50'],
            'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortTable' => [
                'JUNIPER-VIRTUALCHASSIS-MIB::jnxVirtualChassisPortInOctets."0.vcp-255/0/1"' => '900',
            ],
        ]);
        $samples = $os->pollPorts(collect([1 => $eth, 10000001 => $vcp]));
        $this->assertSame('900', $samples[10000001]->counters['ifInOctets']);
    }

    public function testCustomDescriptionParsersRunDuringDiscovery(): void
    {
        $root = sys_get_temp_dir() . '/port-parser-' . bin2hex(random_bytes(8));
        File::makeDirectory("$root/includes", recursive: true);
        LibrenmsConfig::set('install_dir', $root);
        LibrenmsConfig::set('ports.description_parser', 'includes/custom.php');
        $device = Device::factory()->create();
        $rows = [['ifIndex' => 1, 'ifDescr' => 'eth1', 'ifAlias' => 'uplink']];
        try {
            file_put_contents("$root/includes/custom.php", '<?php return fn (string $ifName, int $port_id) => ["descr" => $ifName . "/" . $port_id];');
            $this->discoverRows($device, $rows);
            $port = $device->ports()->sole();
            $this->assertSame('eth1/' . $port->port_id, $port->port_descr_descr);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function testVendorOnlyPortsUseTheSameIdentityInDiscoveryAndPolling(): void
    {
        $device = Device::factory()->create(['os' => 'bison']);
        DeviceCache::setPrimary($device->device_id);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['port_association_mode' => 'ifName'],
        ])]));
        $os = Mockery::mock(Bison::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $interfaces = [
            'BISON-ROUTER-MIB::vifPort.1' => 'wan', 'BISON-ROUTER-MIB::vifPort.2' => 'lan',
            'BISON-ROUTER-MIB::vifName.1' => 'WAN uplink', 'BISON-ROUTER-MIB::vifName.2' => 'LAN interface',
            'BISON-ROUTER-MIB::vifRxOctets.1' => '42', 'BISON-ROUTER-MIB::vifRxOctets.2' => '15',
        ];
        $this->fakeDevice(['BISON-ROUTER-MIB::vifTable' => $interfaces]);
        $this->discoverRows($device, $os->discoverPorts());
        $this->assertCount(2, $device->ports);
        $known = $device->ports->where('ifName', 'wan')->keyBy('ifIndex');
        $samples = $os->pollPorts($known);
        $this->assertSame('42', $samples[1001]->counters['ifInOctets']);
        $this->assertSame('wan', $samples[1001]->ifName);

        $os->allows('dataSource')->with(PollingMethodType::Snmp, PortDataSource::class)->andReturn($os);
        $device->ports()->where('ifName', 'lan')->update(['disabled' => true]);
        $this->fakeDevice(['BISON-ROUTER-MIB::vifTable' => ['BISON-ROUTER-MIB::vifPort.1' => 'replacement'] + $interfaces]);
        $store = Mockery::mock(DataStorageInterface::class);
        $store->shouldNotReceive('put');
        new Ports()->poll($os, $store);
        $this->assertNull($known[1001]->fresh()->poll_time);
    }

    public function testExalinkPortRowsKeepTheirDerivedInterfaceIndexes(): void
    {
        $device = Device::factory()->create(['os' => 'exalink-fusion']);
        DeviceCache::setPrimary($device->device_id);
        $os = Mockery::mock(ExalinkFusion::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $this->fakeDevice(['EXALINK-FUSION-MIB::fusionPortTable' => [
            'EXALINK-FUSION-MIB::fusionPortName.2.3' => 'Line card 2 port 3',
            'EXALINK-FUSION-MIB::fusionPortName[1][5]' => 'Line card 1 port 5',
            'EXALINK-FUSION-MIB::fusionPortName.4' => 'Missing port index',
            'EXALINK-FUSION-MIB::fusionPortHasSignal.1.6' => 'true',
        ]]);

        $ports = $os->discoverPorts();

        $this->assertSame([19 => 'Line card 2 port 3', 5 => 'Line card 1 port 5'], $ports->pluck('ifName', 'ifIndex')->all());
    }

    public function testMoxaVendorCountersOverrideOnlyTheMeasurementsTheyReport(): void
    {
        $device = Device::factory()->create(['os' => 'mx-nos']);
        DeviceCache::setPrimary($device->device_id);
        $ports = [];
        foreach ([1, 2] as $index) {
            $ports[$index] = $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index"]);
        }
        $os = Mockery::mock(MxNos::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('mx-nos');
        $this->fakeDevice([
            'IF-MIB::ifTable' => ['IF-MIB::ifDescr.1' => 'eth1', 'IF-MIB::ifDescr.2' => 'eth2', 'IF-MIB::ifInDiscards.1' => '23'],
            'IF-MIB::ifXTable' => ['IF-MIB::ifHCInOctets.1' => '0', 'IF-MIB::ifHCInOctets.2' => '99'],
            'MOXA-TCST-MIB::tcstStatGroupTable' => [
                'MOXA-TCST-MIB::tcstStatRxTotalOctets.1' => '42', 'MOXA-TCST-MIB::tcstStatRxMulticastPackets.1' => '10',
                'MOXA-TCST-MIB::tcstStatRxNonUnicastPackets.1' => '15', 'MOXA-TCST-MIB::tcstStatRxUnknownProtosPackets.1' => '0',
            ],
        ]);
        $os->discoverPorts();
        $samples = $os->pollPorts(collect($ports));
        $this->assertSame('42', $samples[1]->counters['ifInOctets']);
        $this->assertSame('99', $samples[2]->counters['ifInOctets']);
        $this->assertSame('10', $samples[1]->counters['ifInMulticastPkts']);
        $this->assertSame('15', $samples[1]->counters['ifInNUcastPkts']);
        $this->assertSame('0', $samples[1]->counters['ifInUnknownProtos']);
        $this->assertSame('23', $samples[1]->counters['ifInDiscards']);
    }

    public function testLuminatoDerivesLinkStatusFromTheCurrentConnectorReading(): void
    {
        $this->requireSnmpsim();
        $os = $this->recordedDevice('luminato', 'luminato_4x4');
        $device = $os->getDevice();
        $this->discoverRows($device, $os->discoverPorts());
        $port = $device->ports()->where('ifIndex', 2)->sole();
        $this->assertSame('down', $port->ifOperStatus?->value);
        $port->update(['ifConnectorPresent' => 'true', 'ifOperStatus' => 'up']);
        foreach (['false', 'true'] as $selected) {
            $device->setAttrib('selected_ports', $selected);
            $samples = $os->pollPorts(collect([2 => $port]));
            $this->assertSame([2], array_keys($samples));
            $this->assertSame(IfOperStatus::Down, $samples[2]->ifOperStatus);
        }
    }

    public function testTrellixPollingKeepsPreviouslyAssignedIndexes(): void
    {
        $this->requireSnmpsim();
        $os = $this->recordedDevice('mlos-nsp', 'mlos-nsp_ns9500');
        $device = $os->getDevice();
        $port = $device->ports()->create(['ifIndex' => 90, 'ifName' => 'G0/1', 'ifDescr' => 'G0/1']);
        $this->discoverRows($device, $os->discoverPorts());
        $this->assertEquals(90, $port->fresh()->ifIndex);
        $this->assertSame('G0/1', $port->fresh()->ifName);
        foreach (['false', 'true'] as $selected) {
            $device->setAttrib('selected_ports', $selected);
            $samples = $os->pollPorts(collect([90 => $port]));
            $this->assertSame('G0/1', $samples[90]->ifName);
            $this->assertNotNull($samples[90]->counters['ifInOctets']);
        }
    }

    public function testDiscoveryReservesIndexesUsingTheEffectiveAlias(): void
    {
        LibrenmsConfig::set('default_port_association_mode', 'ifAlias');
        $device = Device::factory()->create();
        $device->setAttrib('ifName:eth2', 'custom');
        $port = $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth2', 'ifAlias' => 'custom']);
        $this->discoverRows($device, [
            ['ifIndex' => 1, 'ifName' => 'eth1', 'ifAlias' => 'custom'],
            ['ifIndex' => 2, 'ifName' => 'eth2', 'ifAlias' => 'reported'],
        ]);
        $this->assertEquals(2, $port->fresh()->ifIndex);
        $this->assertSame('eth2', $port->fresh()->ifName);
    }

    public function testAlternativeMethodCanSupplyTheInventoryAndCounters(): void
    {
        $registry = Mockery::mock(PollingMethodRegistry::class)->makePartial();
        $registry->allows('providing')->with(PortDataSource::class)->andReturn([PollingMethodType::UnixAgent]);
        $this->app->instance(PollingMethodRegistry::class, $registry);
        $device = Device::factory()->create();
        $source = Mockery::mock(PortDataSource::class);
        $os = $this->os($device, PollingMethodType::UnixAgent, $source);
        $source->expects('discoverPorts')->andReturn($this->ports([['ifIndex' => 5, 'ifDescr' => 'eth5']]));
        $source->expects('pollPorts')->andReturn($this->samples([['ifIndex' => 5, 'ifInOctets' => 45]]));
        $module = new Ports;
        $module->discover($os);
        $module->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());
        $this->assertEquals(45, $device->ports()->sole()->ifInOctets);
    }

    public function testAliasAssociationUsesTheSameFallbacksAndOverridesInDiscoveryAndPolling(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['port_association_mode' => 'ifAlias'],
        ])]));
        $device->setAttrib('ifName:eth2', 'Local alias');
        $rows = [
            1 => ['ifIndex' => 1, 'ifName' => 'eth1', 'ifDescr' => 'Uplink', 'ifAlias' => '   '],
            2 => ['ifIndex' => 2, 'ifDescr' => 'eth2', 'ifAlias' => 'Reported alias'],
            3 => ['ifIndex' => 3, 'ifName' => 'eth3', 'ifDescr' => 'Downlink', 'ifAlias' => 'Original alias'],
            4 => ['ifIndex' => 4, 'ifName' => 'eth4', 'ifDescr' => 'Customer port', 'ifAlias' => 'Vendor alias'],
        ];
        $os = $this->os($device);
        $os->expects('discoverPorts')->andReturn($this->ports(array_values($rows)));

        $module = new Ports;
        $module->discover($os);
        $ports = $device->ports()->get()->keyBy('ifIndex');
        $this->assertSame('Uplink', $ports[1]->ifAlias);
        $this->assertSame('Local alias', $ports[2]->ifAlias);
        $device->setAttrib('ifName:eth2', 1);

        // A sample without an alias keeps the stored alias of the port with the same name.
        $samples = [
            1 => ['ifInOctets' => '10'] + $rows[1],
            2 => ['ifInOctets' => '20'] + $rows[2],
            3 => ['ifName' => 'eth5', 'ifAlias' => 'Replacement alias', 'ifInOctets' => '30'] + $rows[3],
            4 => ['ifInOctets' => '40'] + array_diff_key($rows[4], ['ifAlias' => true]),
        ];
        $os->expects('pollPorts')->with(Mockery::on(fn ($known): bool => $known->keys()->all() === [1, 2, 3, 4]))
            ->andReturn($this->samples(array_values($samples)));

        $module->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $this->assertSame([1 => 10, 2 => 20, 3 => null, 4 => 40], $device->ports()->orderBy('ifIndex')->pluck('ifInOctets', 'ifIndex')->all());
    }

    /**
     * Answer SNMP requests like a device holding these tables. A walk of a table or of one of its columns returns its values.
     *
     * @param  array<string, array<string, string>>  $tables  Values keyed by "MIB::column.index", under "MIB::table"
     * @param  array<string, string>  $failing  The error the device returns for a table or column
     * @param  array<string, array<string, array<string, string>>|string>  $contexts  The tables of other contexts or the error they answer with, an unknown context times out
     */
    private function fakeDevice(array $tables, array $failing = [], array $contexts = []): void
    {
        $respond = function (SnmpQueryOptions $options, array $oids, \Closure $select) use ($tables, $failing, $contexts): SnmpResponse {
            $context = $options->context === '' ? $tables : $contexts[$options->context] ?? null;
            if ($context === null) {
                return new SnmpResponse([], 'Timeout: No Response from udp:127.0.0.1:161', 1);
            }
            if (is_string($context)) {
                return new SnmpResponse([], $context, 1);
            }
            $values = $select($context, array_merge(...array_values($context)));
            $message = array_find($failing, fn (string $error, string $broken): bool => array_any(
                [...$oids, ...array_keys($values)], fn (string $oid): bool => $oid === $broken || str_starts_with($oid, "$broken."),
            ));

            return $message === null ? new SnmpResponse($values) : new SnmpResponse($values, $message, 1);
        };
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('walk')->andReturnUsing(fn (string $target, string $oid, SnmpConfig $config, SnmpQueryOptions $options): SnmpResponse => $respond(
            $options, [$oid], fn (array $context, array $values) => $context[$oid] ?? array_filter($values, fn (string $key): bool => str_starts_with($key, "$oid."), ARRAY_FILTER_USE_KEY),
        ));
        $backend->allows('next')->andReturnUsing(fn (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options): SnmpResponse => $respond(
            $options, $oids, fn (array $context, array $values): array => array_slice(array_filter($values, fn (string $key): bool => str_starts_with($key, "$oids[0]."), ARRAY_FILTER_USE_KEY), 0, 1),
        ));
        $backend->allows('get')->andReturnUsing(fn (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options): SnmpResponse => $respond(
            $options, $oids, fn (array $context, array $values): array => array_intersect_key($values, array_flip($oids)),
        ));
    }

    private function legacyDevice(): Device
    {
        $device = Device::factory()->create(['os' => 'generic']);
        DeviceCache::setPrimary($device->device_id);
        foreach ([1, 2] as $index) {
            $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index", 'ifDescr' => "Ethernet $index"]);
        }

        return $device;
    }

    /**
     * Poll with the legacy module. The 32-bit counters in ifEntry are always answered.
     *
     * @param  array<string, string>  $ifXEntry
     * @return list<array{string, string}> The in and out octets stored for each port
     */
    private function pollLegacyPorts(Device $device, array $ifXEntry, string $error = ''): array
    {
        $ifEntry = [
            'ifDescr.1' => 'Ethernet 1', 'ifDescr.2' => 'Ethernet 2',
            'ifType.1' => 'ethernetCsmacd', 'ifType.2' => 'ethernetCsmacd',
            'ifAdminStatus.1' => 'up', 'ifAdminStatus.2' => 'up',
            'ifOperStatus.1' => 'up', 'ifOperStatus.2' => 'up',
            'ifInOctets.1' => '705032704', 'ifInOctets.2' => '700',
            'ifOutOctets.1' => '1705032704', 'ifOutOctets.2' => '800',
        ];
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('walk')->andReturnUsing(fn (string $target, string $oid): SnmpResponse => match ($oid) {
            'IF-MIB::ifXEntry' => new SnmpResponse($ifXEntry, $error, $error === '' ? 0 : 1),
            'ifEntry' => new SnmpResponse($ifEntry),
            default => new SnmpResponse(array_filter($ifEntry, fn (string $key): bool => str_starts_with($key, "$oid."), ARRAY_FILTER_USE_KEY)),
        });
        $stored = [];
        $store = Mockery::mock(DataStorageInterface::class);
        $store->allows('put')->andReturnUsing(function ($device, $name, $tags, $fields) use (&$stored): void {
            $stored[] = [$fields['INOCTETS'], $fields['OUTOCTETS']];
        });
        $this->app->instance('Datastore', $store);

        $attributes = DeviceCache::refresh($device->device_id)->toArray();
        new LegacyPorts()->poll(OS::make($attributes), $store);

        return $stored;
    }

    /** Count the queries of a poll that follows a poll of the same interfaces. */
    private function countPollQueries(int $interfaces): int
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $rows = [];
        foreach (range(1, $interfaces) as $index) {
            $rows[] = ['ifIndex' => $index, 'ifName' => "eth$index", 'ifDescr' => "Ethernet $index", 'ifOperStatus' => 'up', 'ifInOctets' => $index];
        }
        $this->discoverRows($device, $rows);
        $os = $this->os($device);
        $os->allows('pollPorts')->andReturn($this->samples($rows));
        $module = new Ports;
        $store = Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing();
        $module->poll($os, $store);
        $this->travel(300)->seconds();

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $module->poll($os, $store);
        DB::connection()->disableQueryLog();

        return count(DB::connection()->getQueryLog());
    }

    private function recordedDevice(string $osName, string $community): OS
    {
        $device = Device::factory()->create(['hostname' => $this->getSnmpsimIp(), 'os' => $osName]);
        DeviceCache::setPrimary($device->device_id);
        $device = DeviceCache::refresh($device->device_id);
        $method = new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true,
            'settings' => ['port' => $this->getSnmpsimPort(), 'max_repeaters' => 30],
        ]);
        $method->setRelation('secret', new Secret(['secret_type' => SecretType::SnmpCommunity, 'data' => ['community' => $community]]));
        $device->setRelation('pollingMethods', collect([$method]));
        $attributes = $device->getAttributes();

        return OS::make($attributes);
    }

    /** @param list<array{ifIndex: int, ...<string, mixed>}>|Collection<int, Port> $rows */
    private function discoverRows(Device $device, array|Collection $rows): void
    {
        $os = $this->os($device);
        $os->expects('discoverPorts')->andReturn(is_array($rows) ? $this->ports($rows) : $rows);

        new Ports()->discover($os);
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @return Collection<int, Port>
     */
    private function ports(array $rows): Collection
    {
        return collect($rows)->mapWithKeys(fn (array $row): array => [$row['ifIndex'] => IfMibParser::toPort($row['ifIndex'], $row)]);
    }

    /**
     * @param  list<array{ifIndex: int, ...<string, mixed>}>  $rows
     * @return array<int, PortSample>
     */
    private function samples(array $rows): array
    {
        return array_map(IfMibParser::toSample(...), array_column($rows, null, 'ifIndex'));
    }

    private function os(Device $device, PollingMethodType $method = PollingMethodType::Snmp, ?PortDataSource $source = null): OS&Mockery\MockInterface
    {
        if (! $device->polling()->isEnabled($method)) {
            $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => $method, 'enabled' => true])]));
        }
        $os = Mockery::mock(OS::class);
        $os->allows('getDevice')->andReturn($device);
        $os->allows('dataSource')->with($method, PortDataSource::class)->andReturn($source ?? $os);

        return $os;
    }
}
