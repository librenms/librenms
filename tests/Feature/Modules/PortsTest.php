<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Polling\PortDataSource;
use LibreNMS\Modules\Ports;
use LibreNMS\OS;
use LibreNMS\OS\Bison;
use LibreNMS\OS\CxrTs;
use LibreNMS\OS\MxNos;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\RRD\PortRrd;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Util\Module;
use Mockery;

final class PortsTest extends InMemoryDbTestCase
{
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
        $this->discoverRows($device, [2 => ['ifName' => 'eth2', 'ifDescr' => 'Ethernet 2']]);
        $this->assertEquals(0, $second->fresh()->deleted);
        $this->assertTrue($module->dataExists($other));
    }

    public function testDiscoveryReusesPortIdsAndOnlyRetiresAfterANonemptyInventory(): void
    {
        $this->artisan('config:set', ['setting' => 'modules.ports.version', 'value' => '2'])->assertExitCode(0);
        LibrenmsConfig::set('default_port_association_mode', 'ifName');
        $device = Device::factory()->create(['os' => 'generic']);
        $os = $this->os($device);
        $one = ['ifName' => 'eth1', 'ifDescr' => 'Ethernet one'];
        $two = ['ifName' => 'eth2', 'ifDescr' => 'Ethernet two'];
        $os->expects('discoverPorts')->times(4)->andReturn(
            [1 => $one, 2 => $two], [], [2 => $one], [2 => $one, 1 => $two],
        );
        $module = Module::fromName('ports');
        $this->assertInstanceOf(Ports::class, $module);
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

    public function testPollingUsesExistingPortsAndProducesConsecutiveCounterSamples(): void
    {
        $this->freezeTime();
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('selected_ports', 'true');
        $device->setAttrib('ifName:eth1', 'Transit: Example [10G]');
        $port = $device->ports()->create(['ifIndex' => 1, 'ifName' => 'eth1']);
        $other = $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth2', 'disabled' => 1]);
        $row = ['ifName' => 'eth1', 'ifDescr' => 'uplink', 'ifSpeed' => 4294967295, 'ifHighSpeed' => 10000, 'dot3StatsDuplexStatus' => 'fullDuplex',
            'ifPhysAddress' => '00 01 02 03 04 05', 'ifOperStatus' => 'up', 'ifHCInOctets' => '0', 'ifInOctets' => '9999', 'ifInDiscards' => '0'];
        $os = $this->os($device);
        $this->discoverRows($device, [1 => $row, 2 => ['ifName' => 'eth2', 'ifDescr' => 'eth2']]);
        $this->assertEquals(10000000000, $port->fresh()->ifSpeed);
        $this->assertSame('fullDuplex', $port->fresh()->ifDuplex);
        // A vendor or an alternate transport can return extra columns alongside its counters.
        $row['ifHighSpeed'] = 100;
        $row['dot3StatsDuplexStatus'] = 'halfDuplex';
        $os->expects('pollPorts')->with(Mockery::on(fn ($ports) => array_keys($ports) === [1]), true)->times(4)->andReturn(
            [1 => $row], [1 => ['ifHCInOctets' => '900', 'ifInDiscards' => '6'] + $row],
            [1 => ['ifHCInOctets' => '900', 'ifInDiscards' => '6'] + $row], [1 => $row],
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
        $this->travel(300)->seconds();
        $module->poll($os, $store);
        $port->refresh();
        $this->assertEquals(3, $port->ifInOctets_rate);
        $this->assertEquals(6, $port->statistics?->ifInDiscards_delta);
        $this->assertEquals(10000000000, $port->ifSpeed);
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
        $this->discoverRows($device, [1 => $row]);
        $this->assertEquals(100000000, $port->fresh()->ifSpeed);
        $this->assertSame('halfDuplex', $port->fresh()->ifDuplex);
    }

    public function testStatusOnlyPollKeepsTheCounterBaseline(): void
    {
        $this->freezeTime();
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create();
        $port = $device->ports()->create(['ifIndex' => 1]);
        $os = $this->os($device);
        $os->expects('pollPorts')->times(3)->andReturn(
            [1 => ['ifHCInOctets' => '0']],
            [1 => ['ifOperStatus' => 'down', 'ifInOctets' => 'unknown']],
            [1 => ['ifHCInOctets' => '1200']],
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

    public function testCxrRetainsPortsAfterAnInterruptedWalkAndSyncsAfterAnEmptyWalk(): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create(['os' => 'cxr-ts']);
        $os = Mockery::mock(CxrTs::class)->makePartial();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('cxr-ts');
        $os->allows('dataSource')->with(PollingMethodType::Snmp, PortDataSource::class)->andReturn($os);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true])]));
        $serial = $device->ports()->create(['ifIndex' => 1001, 'ifName' => 'Serial1']);
        $ethernet = $device->ports()->create(['ifIndex' => 1, 'ifDescr' => 'eth1']);
        $backend = $this->mock(SnmpBackendInterface::class);
        $backend->allows('walk')->with(Mockery::any(), Mockery::on(fn ($oid) => in_array($oid, [
            'IF-MIB::ifXTable', 'Q-BRIDGE-MIB::dot1qPvid', 'EtherLike-MIB::dot3StatsDuplexStatus',
        ], true)), Mockery::any(), Mockery::any())->andReturn(new SnmpResponse);
        $backend->expects('walk')->with(Mockery::any(), 'IF-MIB::ifTable', Mockery::any(), Mockery::any())
            ->twice()->andReturn(new SnmpResponse(['ifDescr.1' => 'Ethernet 1']));
        $backend->expects('walk')->with(Mockery::any(), 'CXR-TS-MIB::portTable', Mockery::any(), Mockery::any())
            ->twice()->andReturn(
                new SnmpResponse(['baudRate.2' => '19200'], 'Error: OID not increasing: baudRate.2', 1),
                new SnmpResponse(['portTable' => 'No Such Object available on this agent at this OID']),
            );
        $module = new Ports;

        try {
            $module->discover($os);
            $this->fail('An interrupted serial walk must abort ports discovery.');
        } catch (SnmpException $exception) {
            $this->assertStringContainsString('OID not increasing', $exception->getMessage());
        }
        $this->assertDatabaseHas('ports', ['port_id' => $serial->port_id, 'deleted' => false]);
        $this->assertDatabaseHas('ports', ['port_id' => $ethernet->port_id, 'ifDescr' => 'eth1']);
        $this->assertDatabaseCount('ports', 2);

        $module->discover($os);

        $this->assertDatabaseHas('ports', ['port_id' => $serial->port_id, 'deleted' => true]);
        $this->assertDatabaseHas('ports', ['port_id' => $ethernet->port_id, 'ifDescr' => 'Ethernet 1']);
    }

    public function testDiscoveredSpeedIncreaseTunesOnceAtTheNextCounterSample(): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setAttrib('ifName_tune:eth1', 'true');
        $device->setAttrib('ifSpeed:eth1', 1000000000);
        $row = ['ifName' => 'eth1', 'ifDescr' => 'Ethernet one', 'ifHighSpeed' => 0, 'ifSpeed' => 100000000];
        $this->discoverRows($device, [1 => $row]);
        $port = $device->ports()->sole();
        $this->assertEquals(1000000000, $port->ifSpeed);
        $os = $this->os($device);
        $os->expects('pollPorts')->times(3)->andReturn([1 => ['skipCounters' => true]], [1 => ['ifInOctets' => 12]], [1 => ['ifInOctets' => 42]]);
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->twice();
        $module = new Ports;
        $module->poll($os, $store);
        $this->assertNull($port->fresh()->poll_time);

        $device->forgetAttrib('ifSpeed:eth1');
        $this->discoverRows($device, [1 => $row]);
        $port->refresh();
        $this->assertEquals(100000000, $port->ifSpeed);
        Rrd::partialMock()->expects('tune')->with(Mockery::any(), PortRrd::tuneLimits(100000000))->andReturn(true);
        $module->poll($os, $store);
        $this->assertEquals($port->ifSpeed, $port->fresh()->ifSpeed_prev);
        $this->travel(300)->seconds();
        $module->poll($os, $store);
    }

    public function testUnchangedPortMetadataRequiresOnlyTwoCounterWrites(): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create(['os' => 'generic']);
        $os = $this->os($device);
        $rows = [];
        foreach (range(1, 20) as $index) {
            $rows[$index] = ['ifName' => "eth$index", 'ifDescr' => "Ethernet $index", 'ifOperStatus' => 'up', 'ifInOctets' => $index];
        }
        $this->discoverRows($device, $rows);
        $os->expects('pollPorts')->twice()->andReturn($rows + [99 => ['ifDescr' => 'undiscovered']]);
        $module = new Ports;
        $store = Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing();
        $module->poll($os, $store);
        $this->travel(300)->seconds();

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $module->poll($os, $store);
        $queries = array_column(DB::connection()->getQueryLog(), 'query');
        DB::connection()->disableQueryLog();
        $writes = array_filter($queries, fn ($sql) => preg_match('/^(insert|update|delete)/i', $sql));
        $this->assertCount(2, $writes, implode("\n", $writes));
        foreach (['ports', 'ports_statistics'] as $table) {
            $reads = array_filter($queries, fn ($sql) => preg_match('/^select .* from ["`]' . $table . '["`]/i', $sql));
            $this->assertCount(1, $reads, implode("\n", $reads));
        }
        $this->assertDatabaseCount('ports_statistics', 20);
        $this->assertDatabaseCount('ports', 20);
    }

    public function testRegularAndSelectedPollingReadTheSameRecordedCounters(): void
    {
        $this->requireSnmpsim();
        $this->freezeTime();
        LibrenmsConfig::set('modules.ports.version', 2);
        $os = $this->recordedDevice('ios', 'ios');
        $device = $os->getDevice();
        $module = new Ports;
        $store = Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing();
        $requested = [];
        \Event::listen(\App\Events\SnmpQueryExecuted::class, function ($event) use (&$requested): void {
            foreach ($event->oids as $oid) {
                $requested[] = preg_replace('/\.\d+$/', '', $oid);
            }
        });
        $module->discover($os);
        $linkProperties = ['IF-MIB::ifSpeed', 'IF-MIB::ifHighSpeed', 'EtherLike-MIB::dot3StatsDuplexStatus'];
        $this->assertContains('IF-MIB::ifTable', $requested);
        $this->assertContains('IF-MIB::ifXTable', $requested);
        $this->assertContains('EtherLike-MIB::dot3StatsDuplexStatus', $requested);
        $this->assertNotContains('IF-MIB::ifAdminStatus', $requested);
        $this->assertNotContains('IF-MIB::ifHCInOctets', $requested);
        $this->assertContains('ifHCInOctets', explode(',', $device->getAttrib('ports_if_mib_columns')));
        $requested = [];
        $module->poll($os, $store);
        $this->assertContains('IF-MIB::ifHCInOctets', $requested);
        foreach (['ifTable', 'ifXTable', 'ifName', 'ifDescr', 'ifAlias', 'ifConnectorPresent'] as $field) {
            $this->assertNotContains("IF-MIB::$field", $requested);
        }
        $this->travel(300)->seconds();
        $device->ports()->where('ifIndex', '!=', 10115)->update(['disabled' => true]);
        $port = $device->ports()->isValid()->sole();
        $module->poll($os, $store);
        $port->refresh();
        $this->assertEquals(55615, $port->ifInErrors);
        $this->assertGreaterThan(0, $port->ifInOctets);

        $this->travel(300)->seconds();
        $device->setAttrib('selected_ports', 'true');
        $down = $device->ports()->where('ifIndex', 65)->sole();
        $lastSample = now()->timestamp - 300;
        $down->update([
            'disabled' => false, 'ifAdminStatus' => 'down', 'ifOperStatus' => 'down',
            'ifLastChange' => 1, 'poll_time' => $lastSample,
        ]);
        $module->poll($os, $store);
        $this->assertEquals($port->ifInOctets, $port->fresh()->ifInOctets);
        $this->assertEquals(55615, $port->fresh()->ifInErrors);
        $this->assertEquals(300, $port->fresh()->poll_period);
        $down->refresh();
        $this->assertEquals(4525, $down->ifLastChange);
        $this->assertEquals($lastSample, $down->poll_time);
        $this->assertEmpty(array_intersect($linkProperties, $requested));
        $this->assertDoesNotMatchRegularExpression('/EtherLike-MIB::|CISCO-POWER-ETHERNET-EXT-MIB::|CISCO-STACK-MIB::portIfIndex/', implode("\n", $requested));
    }

    public function testAirfiberLtuUsesCumulativePacketCounters(): void
    {
        $this->requireSnmpsim();
        $os = $this->recordedDevice('airos-af-ltu', 'airos-af-ltu_1.4.0');
        $device = $os->getDevice();
        $this->discoverRows($device, $os->discoverPorts());
        $ports = $device->ports()->where('ifIndex', 2)->get()->keyBy('ifIndex')->all();

        $rows = $os->pollPorts($ports, false);

        $this->assertSame('up', $rows[2]['ifOperStatus']);
        $this->assertSame('22098571397723', $rows[2]['ifHCInOctets']);
        $this->assertSame('1386480001277', $rows[2]['ifHCOutOctets']);
        $this->assertSame('0', $rows[2]['ifHCInUcastPkts']);
        $this->assertSame('6', $rows[2]['ifHCOutUcastPkts']);
    }

    public function testPortsWritesInterfaceCountersAndCiscoDrops(): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $device = Device::factory()->create();
        $port = $device->ports()->create(['ifIndex' => 1, 'ifType' => 'ethernetCsmacd', 'ifName' => 'eth1']);
        $os = $this->os($device);
        $drops = ['InRuntsErrs' => '0', 'InputQueueDrops' => '5'];
        $os->expects('pollPorts')->andReturn([1 => [
            'ifInOctets' => '42', 'cie' => $drops, 'dot3StatsFCSErrors' => '1', 'poe' => ['PortConsumption' => 20],
        ]]);
        $store = Mockery::mock(DataStorageInterface::class);
        $store->expects('put')->with($device, 'ports', Mockery::any(), Mockery::on(fn ($fields) => $fields['INOCTETS'] === '42'));
        $store->expects('put')->with($device, 'drops', Mockery::on(fn ($tags) => $tags['rrd_name'] === Rrd::portName($port->port_id, 'cie')), $drops);

        new Ports()->poll($os, $store);
    }

    public function testSparseHighCapacityColumnUsesThe32BitCounterForMissingInterfaces(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['port_association_mode' => 'ifIndex'],
        ])]));
        foreach ([1, 2] as $index) {
            $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index"]);
        }
        $os = Mockery::mock(OS::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('generic');
        $os->expects('portTable')->with(['IF-MIB::ifTable', 'IF-MIB::ifXTable', 'Q-BRIDGE-MIB::dot1qPvid', 'EtherLike-MIB::dot3StatsDuplexStatus'], true)
            ->andReturn([2 => ['ifOperStatus' => 'up', 'ifInOctets' => '42'], 1 => ['ifHCInOctets' => '0']]);
        $os->discoverPorts();
        $this->assertSame('ifOperStatus,ifInOctets,ifHCInOctets', $device->getAttrib('ports_if_mib_columns'));
        $os->expects('portTable')->with(['IF-MIB::ifOperStatus', 'IF-MIB::ifHCInOctets'], true)
            ->andReturn([1 => ['ifOperStatus' => 'up', 'ifHCInOctets' => '0'], 2 => ['ifOperStatus' => 'up']]);
        $os->expects('portTable')->with(['IF-MIB::ifInOctets'], true)->andReturn([1 => ['ifInOctets' => '10'], 2 => ['ifInOctets' => '42']]);
        $ports = $device->ports->keyBy('ifIndex')->all();
        $rows = $os->pollPorts($ports, false);
        $this->assertSame('0', $rows[1]['ifHCInOctets']);
        $this->assertSame('42', $rows[2]['ifInOctets']);
        $this->assertArrayNotHasKey('ifHCInOctets', $rows[2]);
    }

    public function testCustomDescriptionParsersRunDuringDiscovery(): void
    {
        $root = sys_get_temp_dir() . '/port-parser-' . bin2hex(random_bytes(8));
        File::makeDirectory("$root/includes", recursive: true);
        LibrenmsConfig::set('install_dir', $root);
        LibrenmsConfig::set('port_descr_parser', 'includes/custom.php');
        $device = Device::factory()->create();
        $rows = [1 => ['ifDescr' => 'eth1', 'ifAlias' => 'uplink']];
        try {
            file_put_contents("$root/includes/custom.php", '<?php $port_ifAlias = ["descr" => $this_port["ifAlias"], "circuit" => $port_id];');
            $this->discoverRows($device, $rows);
            $port = $device->ports()->sole();
            $this->assertSame('uplink', $port->port_descr_descr);
            $this->assertEquals($port->port_id, $port->port_descr_circuit);
            file_put_contents("$root/includes/custom.php", '<?php return fn (string $ifName, int $port_id) => ["descr" => $ifName . "/" . $port_id];');
            $this->discoverRows($device, $rows);
            $this->assertSame('eth1/' . $port->port_id, $port->fresh()->port_descr_descr);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function testVendorOnlyPortsUseTheSameIdentityInDiscoveryAndPolling(): void
    {
        $device = Device::factory()->create(['os' => 'bison']);
        $device->setRelation('pollingMethods', collect([new DevicePollingMethod([
            'method_type' => PollingMethodType::Snmp, 'enabled' => true, 'settings' => ['port_association_mode' => 'ifName'],
        ])]));
        $os = Mockery::mock(Bison::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $rows = [
            1 => ['vifPort' => 'wan', 'vifName' => 'WAN uplink', 'vifRxOctets' => 42],
            2 => ['vifPort' => 'lan', 'vifName' => 'LAN interface', 'vifRxOctets' => 15],
        ];
        $os->expects('portTable')->with(['BISON-ROUTER-MIB::vifCvid', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort'])->andReturn($rows);
        $os->expects('portTable')->with(['BISON-ROUTER-MIB::vifRxOctets', 'BISON-ROUTER-MIB::vifTxOctets', 'BISON-ROUTER-MIB::vifRxPkts',
            'BISON-ROUTER-MIB::vifTxPkts', 'BISON-ROUTER-MIB::vifName', 'BISON-ROUTER-MIB::vifPort'])->twice()->andReturn($rows, [1 => ['vifPort' => 'replacement']] + $rows);
        $this->discoverRows($device, $os->discoverPorts());
        $this->assertCount(2, $device->ports);
        $known = $device->ports->where('ifName', 'wan')->keyBy('ifIndex')->all();
        $sample = $os->pollPorts($known, false);
        $this->assertSame([1001], array_keys($sample));
        $this->assertSame(42, $sample[1001]['ifInOctets']);
        $this->assertSame([], $os->pollPorts($known, true));
    }

    public function testMoxaVendorCountersOverrideOnlyTheMeasurementsTheyReport(): void
    {
        $device = Device::factory()->create(['os' => 'mx-nos']);
        $device->setAttrib('ports_if_mib_columns', 'ifHCInOctets,ifInDiscards');
        $ports = [];
        foreach ([1, 2] as $index) {
            $ports[$index] = $device->ports()->create(['ifIndex' => $index, 'ifName' => "eth$index"]);
        }
        $os = Mockery::mock(MxNos::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $os->allows('getName')->andReturn('mx-nos');
        $os->allows('portAssociationMode')->andReturn('ifIndex');
        $os->expects('portTable')->with(['IF-MIB::ifInDiscards', 'IF-MIB::ifHCInOctets'], true)->andReturn([
            1 => ['ifHCInOctets' => '0', 'ifInDiscards' => '23'], 2 => ['ifHCInOctets' => '99'],
        ]);
        $os->expects('portTable')->with(['MOXA-TCST-MIB::tcstStatGroupTable'])->andReturn([1 => [
            'tcstStatRxTotalOctets' => '42', 'tcstStatRxMulticastPackets' => '10',
            'tcstStatRxNonUnicastPackets' => '15', 'tcstStatRxUnknownProtosPackets' => '0',
        ]]);

        $rows = $os->pollPorts($ports, false);
        $this->assertArrayNotHasKey('ifHCInOctets', $rows[1]);
        $this->assertSame('42', $rows[1]['ifInOctets']);
        $this->assertSame('99', $rows[2]['ifHCInOctets']);
        $this->assertSame('10', $rows[1]['ifInMulticastPkts']);
        $this->assertSame('15', $rows[1]['ifInNUcastPkts']);
        $this->assertSame('0', $rows[1]['ifInUnknownProtos']);
        $this->assertSame('23', $rows[1]['ifInDiscards']);
    }

    public function testLuminatoDerivesLinkStatusFromTheCurrentConnectorReading(): void
    {
        $this->requireSnmpsim();
        $os = $this->recordedDevice('luminato', 'luminato_4x4');
        $device = $os->getDevice();
        $this->discoverRows($device, $os->discoverPorts());
        $port = $device->ports()->where('ifIndex', 2)->sole();
        $port->update(['ifConnectorPresent' => 'true', 'ifOperStatus' => 'up']);
        foreach ([false, true] as $selected) {
            $rows = $os->pollPorts([2 => $port], $selected);
            $this->assertSame('down', $rows[2]['ifOperStatus']);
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
        foreach ([false, true] as $selected) {
            $rows = $os->pollPorts([90 => $port], $selected);
            $this->assertSame([90], array_keys($rows));
            $this->assertSame('G0/1', $rows[90]['ifName']);
            $this->assertArrayHasKey('ifInOctets', $rows[90]);
        }
    }

    public function testDiscoveryReservesIndexesUsingTheEffectiveAlias(): void
    {
        LibrenmsConfig::set('default_port_association_mode', 'ifAlias');
        $device = Device::factory()->create();
        $device->setAttrib('ifName:eth2', 'custom');
        $port = $device->ports()->create(['ifIndex' => 2, 'ifName' => 'eth2', 'ifAlias' => 'custom']);
        $this->discoverRows($device, [
            1 => ['ifName' => 'eth1', 'ifAlias' => 'custom'],
            2 => ['ifName' => 'eth2', 'ifAlias' => 'reported'],
        ]);
        $this->assertEquals(2, $port->fresh()->ifIndex);
        $this->assertSame('eth2', $port->fresh()->ifName);
    }

    public function testAlternativeMethodCanSupplyTheInventoryAndCounters(): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $registry = Mockery::mock(PollingMethodRegistry::class)->makePartial();
        $registry->allows('providing')->with(PortDataSource::class)->andReturn([PollingMethodType::UnixAgent]);
        $this->app->instance(PollingMethodRegistry::class, $registry);
        $device = Device::factory()->create();
        $source = Mockery::mock(PortDataSource::class);
        $os = $this->os($device, PollingMethodType::UnixAgent, $source);
        $source->expects('discoverPorts')->andReturn([5 => ['ifDescr' => 'eth5']]);
        $source->expects('pollPorts')->andReturn([5 => ['ifInOctets' => 45]]);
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
            1 => ['ifName' => 'eth1', 'ifDescr' => 'Uplink', 'ifAlias' => '   '],
            2 => ['ifDescr' => 'eth2', 'ifAlias' => 'Reported alias'],
            3 => ['ifName' => 'eth3', 'ifDescr' => 'Downlink', 'ifAlias' => 'Original alias'],
            4 => ['ifName' => 'eth4', 'ifDescr' => 'Customer port', 'ifAlias' => 'Vendor alias'],
        ];
        $os = Mockery::mock(OS::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $os->allows('getDevice')->andReturn($device);
        $os->expects('discoverPortRows')->andReturn($rows);

        $this->discoverRows($device, $os->discoverPorts());
        $ports = $device->ports()->get()->keyBy('ifIndex');
        $this->assertSame('Uplink', $ports[1]->ifAlias);
        $this->assertSame('Local alias', $ports[2]->ifAlias);
        $device->setAttrib('ifName:eth2', 1);

        $samples = [
            1 => ['ifInOctets' => '10'] + $rows[1],
            2 => ['ifInOctets' => '20'] + $rows[2],
            3 => ['ifName' => 'eth5', 'ifAlias' => 'Replacement alias', 'ifInOctets' => '30', 'keepStoredAlias' => true] + $rows[3],
            4 => ['ifAlias' => '', 'ifInOctets' => '40', 'keepStoredAlias' => true] + $rows[4],
        ];
        $os->expects('pollPortRows')->with($ports->all(), false)->andReturn($samples);

        $this->assertSame([1 => $samples[1], 2 => $samples[2], 4 => $samples[4]], $os->pollPorts($ports->all(), false));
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

    /** @param array<array-key, array<string, mixed>> $rows */
    private function discoverRows(Device $device, array $rows): void
    {
        LibrenmsConfig::set('modules.ports.version', 2);
        $os = $this->os($device);
        $os->expects('discoverPorts')->andReturn($rows);

        new Ports()->discover($os);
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
