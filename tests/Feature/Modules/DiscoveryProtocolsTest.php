<?php

declare(strict_types=1);

/**
 * DiscoveryProtocolsTest.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Feature\Modules;

use App\Actions\Device\AutoDiscoverDevice;
use App\Actions\Device\ValidateDeviceAndCreate;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Ipv4Address;
use App\Models\Ipv4Mac;
use App\Models\Port;
use App\Models\PortsFdb;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Enum\LldpPortIdSubtype;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Modules\DiscoveryProtocols;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class DiscoveryProtocolsTest extends DBTestCase
{
    use DatabaseTransactions;

    private Device $device;
    private Port $localPort;

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('autodiscovery.xdp', false);
        LibrenmsConfig::set('autodiscovery.ospf', false);
        LibrenmsConfig::set('autodiscovery.ospfv3', false);
        LibrenmsConfig::set('discovery.fdb_neighbors', true);
        LibrenmsConfig::set('discovery_by_ip', false);
        LibrenmsConfig::set('nets', []);
        LibrenmsConfig::set('autodiscovery.nets-exclude', []);
        LibrenmsConfig::set('autodiscovery.xdp_exclude.sysname_regexp', []);
        LibrenmsConfig::set('autodiscovery.xdp_exclude.sysdesc_regexp', []);
        LibrenmsConfig::set('autodiscovery.cdp_exclude.platform_regexp', []);

        $this->device = Device::factory()->create(['hostname' => 'local.dp.test', 'ip' => null, 'os' => 'generic']);
        $this->localPort = Port::factory()->create(['device_id' => $this->device->device_id, 'ifName' => 'Gi0/1', 'ifIndex' => 1]);
    }

    public function testLinksAreSynced(): void
    {
        $module = new DiscoveryProtocols;

        $module->discover($this->os(
            lldp: [
                $this->neighbor(['sysName' => 'switch-a', 'portId' => 'eth1', 'sysDescr' => 'Switch A']),
                $this->neighbor(['sysName' => 'switch-b', 'portId' => 'eth2']),
            ],
            cdp: [
                $this->neighbor(['protocol' => 'cdp', 'sysName' => 'router-c', 'portId' => 'Gi0/0', 'platform' => 'cisco ISR4331']),
            ],
        ));

        $links = $this->device->links()->orderBy('remote_hostname')->get();
        $this->assertSame(['router-c', 'switch-a', 'switch-b'], $links->pluck('remote_hostname')->all());
        $this->assertSame(['cdp', 'lldp', 'lldp'], $links->pluck('protocol')->all());
        $this->assertSame(['cisco ISR4331', null, null], $links->pluck('remote_platform')->all());
        $this->assertSame('Switch A', $links[1]->remote_version);
        $this->assertEquals([$this->localPort->port_id], $links->pluck('local_port_id')->unique()->values()->all());
        $this->assertEquals([0], $links->pluck('remote_device_id')->unique()->values()->all());
        $this->assertTrue($module->dataExists($this->device));

        $kept_id = $links[1]->id;
        $module->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'switch-a', 'portId' => 'eth1', 'sysDescr' => 'Switch A v2']),
        ]));

        $link = $this->device->links()->sole();
        $this->assertSame($kept_id, $link->id, 'Existing link should be updated, not replaced');
        $this->assertSame('Switch A v2', $link->remote_version);

        $this->assertSame(1, $module->cleanup($this->device));
        $this->assertFalse($module->dataExists($this->device));
    }

    public function testLinksToKnownDevicesAndPorts(): void
    {
        $remote = Device::factory()->create(['hostname' => 'remote.dp.test', 'sysName' => 'remote', 'ip' => null, 'os' => 'generic']);
        $remotePort = Port::factory()->create(['device_id' => $remote->device_id, 'ifName' => 'xe-0/0/1', 'ifIndex' => 501]);

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'remote.dp.test', 'portId' => 'xe-0/0/1']),
            // no name advertised, found by mac, named after the device
            $this->neighbor(['chassisMac' => 'feed00aa0001', 'portId' => 'xe-0/0/1']),
        ]));
        Port::where('port_id', $remotePort->port_id)->update(['ifPhysAddress' => 'feed00aa0001']);
        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'remote.dp.test', 'portId' => 'xe-0/0/1']),
            $this->neighbor(['chassisMac' => 'feed00aa0001', 'portId' => 'xe-0/0/1']),
        ]));

        $links = $this->device->links()->orderBy('remote_hostname')->get();
        $this->assertSame(['remote', 'remote.dp.test'], $links->pluck('remote_hostname')->all());
        $this->assertEquals([$remote->device_id, $remote->device_id], $links->pluck('remote_device_id')->all());
        $this->assertEquals([$remotePort->port_id, $remotePort->port_id], $links->pluck('remote_port_id')->all());
    }

    /** @return list<array{string}> */
    public static function reusedAddressNames(): array
    {
        return [['site1-access'], ['192.168.1.11']];
    }

    #[DataProvider('reusedAddressNames')]
    public function testLldpLinkUsesMacWhenManagementIpIsReusedAcrossSites(string $sysName): void
    {
        $remote = Device::factory()->create(['hostname' => '172.19.7.11', 'ip' => '172.19.7.11', 'sysName' => 'site1-access', 'os' => 'generic']);
        $otherSite = Device::factory()->create(['hostname' => '192.168.1.11', 'ip' => '192.168.1.11']);
        $remotePort = Port::factory()->create([
            'device_id' => $remote->device_id,
            'ifName' => 'eth0',
            'ifPhysAddress' => 'feed00020962',
        ]);
        $otherPort = Port::factory()->create(['device_id' => $otherSite->device_id]);
        foreach ([$remotePort, $otherPort] as $port) {
            Ipv4Address::factory()->create(['port_id' => $port->port_id, 'ipv4_address' => '192.168.1.11']);
        }

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor([
                'sysName' => $sysName,
                'managementIp' => '192.168.1.11',
                'portId' => 'feed00020962',
                'portIdSubtype' => LldpPortIdSubtype::MacAddress,
                'portMac' => 'feed00020962',
            ]),
        ]));

        $link = $this->device->links()->sole();
        $this->assertSame($remote->device_id, $link->remote_device_id);
        $this->assertSame($remotePort->port_id, $link->remote_port_id);
    }

    public function testFdbIdentifiesDirectSwitchInsteadOfDownstreamLldpNeighbor(): void
    {
        $this->localPort->ifPhysAddress = 'feed00000001';
        $this->localPort->save();

        $switch = Device::factory()->create([
            'hostname' => 'intermediate-switch.dp.test',
            'sysName' => 'intermediate-switch',
            'type' => 'network',
        ]);
        $switchCpu = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifName' => 'CPU',
            'ifPhysAddress' => 'feed00000002',
        ]);
        $switchUplink = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifName' => 'P1',
            'ifPhysAddress' => 'feed00000003',
        ]);
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => $switchCpu->ifPhysAddress,
            'vlan' => 1,
        ]);
        PortsFdb::forceCreate([
            'device_id' => $switch->device_id,
            'port_id' => $switchUplink->port_id,
            'mac_address' => $this->localPort->ifPhysAddress,
            'vlan' => 1,
        ]);

        $rockwell = Device::factory()->create([
            'hostname' => 'rockwell.dp.test',
            'sysName' => 'rockwell',
            'type' => 'server',
        ]);
        Port::factory()->create(['device_id' => $rockwell->device_id, 'ifName' => 'lo0', 'ifIndex' => 1]);

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'rockwell.dp.test', 'portId' => '1']),
        ]));

        $link = $this->device->links()->sole();
        $this->assertSame('fdb', $link->protocol);
        $this->assertSame($switch->device_id, $link->remote_device_id);
        $this->assertSame($switchUplink->port_id, $link->remote_port_id);
        $this->assertSame('P1', $link->remote_port);
    }

    public function testFdbNeighborSettingSupportsGlobalAndDeviceOverrides(): void
    {
        $this->localPort->ifPhysAddress = 'feed00000001';
        $this->localPort->save();

        $switch = Device::factory()->create(['type' => 'network']);
        $switchCpu = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifPhysAddress' => 'feed00000002',
        ]);
        $switchUplink = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifPhysAddress' => 'feed00000003',
        ]);
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => $switchCpu->ifPhysAddress,
            'vlan' => 1,
        ]);
        PortsFdb::forceCreate([
            'device_id' => $switch->device_id,
            'port_id' => $switchUplink->port_id,
            'mac_address' => $this->localPort->ifPhysAddress,
            'vlan' => 1,
        ]);

        (new DiscoveryProtocols)->discover($this->os());
        $this->assertSame('fdb', $this->device->links()->sole()->protocol);

        LibrenmsConfig::set('discovery.fdb_neighbors', false);
        (new DiscoveryProtocols)->discover($this->os());
        $this->assertFalse($this->device->links()->exists());

        $this->device->setAttrib('override_fdb_neighbors', 'true');
        (new DiscoveryProtocols)->discover($this->os());
        $this->assertSame('fdb', $this->device->links()->sole()->protocol);

        $this->device->setAttrib('override_fdb_neighbors', 'false');
        LibrenmsConfig::set('discovery.fdb_neighbors', true);
        (new DiscoveryProtocols)->discover($this->os());
        $this->assertFalse($this->device->links()->exists());
    }

    public function testSingleFdbMacCreatesPingOnlyDeviceAndInferredLink(): void
    {
        LibrenmsConfig::set('nets', ['203.0.113.0/24']);
        $mac = 'feed00000004';
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => $mac,
            'vlan' => 3478,
        ]);
        Ipv4Mac::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => $mac,
            'ipv4_address' => '203.0.113.12',
        ]);

        app()->bind(ValidateDeviceAndCreate::class, fn (): object => new class
        {
            public function execute(Device $device, Collection $pollingMethods): bool
            {
                $device->poller_group = $device->poller_group ?: LibrenmsConfig::get('default_poller_group', 0);
                $device->status_reason = '';

                if (! $device->save()) {
                    return false;
                }

                foreach ($pollingMethods as $pollingMethod) {
                    $pollingMethod->device_id = $device->device_id;
                    $pollingMethod->save();
                }

                return true;
            }
        });

        (new DiscoveryProtocols)->discover($this->os());

        $pingOnlyDevice = Device::where('hostname', '203.0.113.12')->sole();
        $this->assertTrue($pingOnlyDevice->polling()->isEnabled(PollingMethodType::Icmp));
        $this->assertFalse($pingOnlyDevice->polling()->isEnabled(PollingMethodType::Snmp));
        $this->assertSame('ping', $pingOnlyDevice->os);

        $link = $this->device->links()->sole();
        $this->assertSame('fdb', $link->protocol);
        $this->assertSame($pingOnlyDevice->device_id, $link->remote_device_id);
        $this->assertSame('203.0.113.12', $link->remote_hostname);
        $this->assertSame('fe:ed:00:00:00:04', $link->remote_port);
        $this->assertStringContainsString('may be behind an unmanaged bridge', $link->remote_version);
    }

    public function testFdbInferencePreservesLinkToUnknownProtocolNeighbor(): void
    {
        $this->localPort->ifPhysAddress = 'feed00000001';
        $this->localPort->save();

        $switch = Device::factory()->create(['type' => 'network']);
        $switchCpu = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifPhysAddress' => 'feed00000002',
        ]);
        $switchUplink = Port::factory()->create([
            'device_id' => $switch->device_id,
            'ifPhysAddress' => 'feed00000003',
        ]);
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => $switchCpu->ifPhysAddress,
            'vlan' => 1,
        ]);
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => 'feed00000004',
            'vlan' => 1,
        ]);
        PortsFdb::forceCreate([
            'device_id' => $switch->device_id,
            'port_id' => $switchUplink->port_id,
            'mac_address' => $this->localPort->ifPhysAddress,
            'vlan' => 1,
        ]);

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'unmanaged-switch.dp.test', 'portId' => 'Gi0/2']),
        ]));

        $link = $this->device->links()->sole();
        $this->assertSame('lldp', $link->protocol);
        $this->assertSame('unmanaged-switch.dp.test', $link->remote_hostname);
        $this->assertSame(0, $link->remote_device_id);
    }

    public function testFdbEndpointDoesNotCreateDeviceOutsideConfiguredNets(): void
    {
        $this->assertFdbEndpointIsNotCreated(['198.51.100.0/24'], []);
    }

    public function testFdbEndpointDoesNotCreateDeviceInExcludedNets(): void
    {
        $this->assertFdbEndpointIsNotCreated(['203.0.113.0/24'], ['203.0.113.0/24']);
    }

    /**
     * @param  list<string>  $nets
     * @param  list<string>  $excludedNets
     */
    private function assertFdbEndpointIsNotCreated(array $nets, array $excludedNets): void
    {
        LibrenmsConfig::set('nets', $nets);
        LibrenmsConfig::set('autodiscovery.nets-exclude', $excludedNets);
        PortsFdb::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => 'feed00000004',
            'vlan' => 3478,
        ]);
        Ipv4Mac::forceCreate([
            'device_id' => $this->device->device_id,
            'port_id' => $this->localPort->port_id,
            'mac_address' => 'feed00000004',
            'ipv4_address' => '203.0.113.12',
        ]);

        (new DiscoveryProtocols)->discover($this->os());

        $this->assertDatabaseMissing('devices', ['hostname' => '203.0.113.12']);
        $link = $this->device->links()->sole();
        $this->assertSame(0, $link->remote_device_id);
        $this->assertSame('203.0.113.12', $link->remote_hostname);
    }

    public function testMultipleFdbMacsDoNotCreateAnInferredEndpoint(): void
    {
        foreach (['feed00000004', 'feed00000005'] as $mac) {
            PortsFdb::forceCreate([
                'device_id' => $this->device->device_id,
                'port_id' => $this->localPort->port_id,
                'mac_address' => $mac,
                'vlan' => 3478,
            ]);
        }

        (new DiscoveryProtocols)->discover($this->os());

        $this->assertSame(0, $this->device->links()->count());
    }

    public function testNeighborsWithoutLocalPortOrNameAreSkipped(): void
    {
        (new DiscoveryProtocols)->discover($this->os(lldp: [
            new Neighbor('lldp', null, sysName: 'no-local-port', portId: 'eth0'),
            $this->neighbor(['portId' => 'eth0']), // no name
            $this->neighbor(['sysDescr' => 'HPE ProLiant DL360 Gen10']), // only a description
        ]));

        $link = $this->device->links()->sole();
        $this->assertSame('HPE ProLiant DL360 Gen10', $link->remote_hostname);
        $this->assertSame('', $link->remote_port);
    }

    public function testRemotePortLabel(): void
    {
        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'by-name', 'portId' => 'eth0', 'portDescr' => 'uplink']),
            $this->neighbor(['sysName' => 'by-mac', 'portId' => 'aca31ec34be6', 'portIdSubtype' => LldpPortIdSubtype::MacAddress, 'portMac' => 'aca31ec34be6']),
            $this->neighbor(['sysName' => 'by-descr', 'portDescr' => 'PCI-E Slot 3, Port 1']),
            $this->neighbor(['sysName' => 'vmware', 'portId' => 'vmnic5', 'portMac' => '000af7ecd161']),
        ]));

        $this->assertSame(
            ['by-descr' => 'PCI-E Slot 3, Port 1', 'by-mac' => 'ac:a3:1e:c3:4b:e6', 'by-name' => 'eth0', 'vmware' => 'vmnic5'],
            $this->device->links()->orderBy('remote_hostname')->pluck('remote_port', 'remote_hostname')->all(),
        );
    }

    public function testAutodiscovery(): void
    {
        LibrenmsConfig::set('autodiscovery.xdp', true);
        LibrenmsConfig::set('discovery_by_ip', true);
        $added = Device::factory()->create(['hostname' => 'added.dp.test', 'ip' => null, 'os' => 'generic']);

        $this->mockAutoDiscover(function (MockInterface $mock) use ($added): void {
            // each target is only attempted once, even if seen on several ports
            $mock->shouldReceive('execute')->once()->with('unresolvable', Mockery::any(), 'LLDP', Mockery::type(Port::class))->andReturnNull();
            $mock->shouldReceive('execute')->once()->with('192.0.2.10', Mockery::any(), 'LLDP', Mockery::type(Port::class))->andReturn($added);
            $mock->shouldReceive('execute')->once()->with('new-cdp', Mockery::any(), 'CDP', Mockery::type(Port::class))->andReturnNull();
        });

        (new DiscoveryProtocols)->discover($this->os(
            lldp: [
                $this->neighbor(['sysName' => 'unresolvable', 'managementIp' => '192.0.2.10', 'portId' => 'eth0']),
                $this->neighbor(['sysName' => 'unresolvable', 'managementIp' => '192.0.2.10', 'portId' => 'eth1']),
            ],
            cdp: [
                $this->neighbor(['protocol' => 'cdp', 'sysName' => 'new-cdp', 'portId' => 'Gi0/0']),
            ],
        ));

        $this->assertEquals(
            [$added->device_id, $added->device_id, 0],
            $this->device->links()->orderBy('protocol', 'desc')->orderBy('remote_port')->pluck('remote_device_id')->all(),
        );
    }

    public function testAmbiguousKnownIpIsNotAutodiscoveredButNewNamesStillAre(): void
    {
        LibrenmsConfig::set('autodiscovery.xdp', true);
        LibrenmsConfig::set('discovery_by_ip', true);
        foreach (range(1, 2) as $index) {
            $remote = Device::factory()->create(['hostname' => $index === 1 ? '192.0.2.209' : "known-$index.dp.test", 'sysName' => '192.0.2.209']);
            $port = Port::factory()->create(['device_id' => $remote->device_id]);
            Ipv4Address::factory()->create(['port_id' => $port->port_id, 'ipv4_address' => '192.0.2.209']);
        }
        $this->mockAutoDiscover(function (MockInterface $mock): void {
            $mock->shouldReceive('execute')->once()->with('new.dp.test', Mockery::any(), 'LLDP', Mockery::any())->andReturnNull();
        });

        $module = new DiscoveryProtocols;
        $module->discover($this->os(lldp: [
            $this->neighbor(['managementIp' => '192.0.2.209', 'sysDescr' => 'Unknown switch']),
            $this->neighbor(['managementIp' => '192.0.2.209', 'sysName' => '192.0.2.209', 'portId' => 'eth2']),
            $this->neighbor(['managementIp' => '192.0.2.209', 'sysName' => 'new.dp.test', 'portId' => 'eth0']),
            $this->neighbor(['managementIp' => '192.0.2.209', 'sysName' => 'new.dp.test', 'portId' => 'eth1']),
        ]));
        $this->assertSame(4, $this->device->links()->count());
        $this->assertEquals([0], $this->device->links()->pluck('remote_device_id')->unique()->values()->all());
    }

    public function testAutodiscoveryWithoutLocalPortOrRemotePort(): void
    {
        LibrenmsConfig::set('autodiscovery.xdp', true);

        $this->mockAutoDiscover(function (MockInterface $mock): void {
            $mock->shouldReceive('execute')->once()->with('no-local-port', Mockery::any(), 'LLDP', null)->andReturnNull();
            $mock->shouldReceive('execute')->once()->with('cdp-phone', Mockery::any(), 'CDP', Mockery::type(Port::class))->andReturnNull();
        });

        (new DiscoveryProtocols)->discover($this->os(
            lldp: [new Neighbor('lldp', null, sysName: 'no-local-port', portId: 'eth0')],
            cdp: [$this->neighbor(['protocol' => 'cdp', 'sysName' => 'cdp-phone'])],
        ));

        // only the neighbor with a local port gets a link
        $link = $this->device->links()->sole();
        $this->assertSame('cdp-phone', $link->remote_hostname);
        $this->assertSame('', $link->remote_port);
    }

    public function testAutodiscoveryTargetsAreNormalized(): void
    {
        LibrenmsConfig::set('autodiscovery.xdp', true);
        LibrenmsConfig::set('discovery_by_ip', true);

        $this->mockAutoDiscover(function (MockInterface $mock): void {
            $mock->shouldReceive('execute')->once()->with('New-Switch', Mockery::any(), 'LLDP', Mockery::any())->andReturnNull();
            $mock->shouldReceive('execute')->once()->with('2001:db8::10', Mockery::any(), 'LLDP', Mockery::any())->andReturnNull();
        });

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'New-Switch', 'managementIp' => '2001:db8::10', 'portId' => 'eth0']),
            $this->neighbor(['sysName' => 'new-switch.', 'managementIp' => '2001:0db8:0000:0000:0000:0000:0000:0010', 'portId' => 'eth1']),
        ]));

        $this->assertSame(2, $this->device->links()->count());
    }

    public function testAutodiscoveryExclusions(): void
    {
        LibrenmsConfig::set('autodiscovery.xdp', true);
        LibrenmsConfig::set('autodiscovery.xdp_exclude.sysname_regexp', ['/^phone-/']);
        LibrenmsConfig::set('autodiscovery.xdp_exclude.sysdesc_regexp', ['/linux/']);
        LibrenmsConfig::set('autodiscovery.cdp_exclude.platform_regexp', ['/^cisco ip phone/']);

        $this->mockAutoDiscover(function (MockInterface $mock): void {
            $mock->shouldReceive('execute')->once()->with('allowed', Mockery::any(), 'LLDP', Mockery::any())->andReturnNull();
        });

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'PHONE-1234', 'portId' => 'eth0']),
            $this->neighbor(['sysName' => 'server1', 'sysDescr' => 'Debian GNU/Linux', 'portId' => 'eth0']),
            $this->neighbor(['sysName' => 'SEP0011', 'platform' => 'Cisco IP Phone 8841', 'portId' => 'eth0']),
            $this->neighbor(['sysName' => 'allowed', 'portId' => 'eth0']),
        ]));

        $this->assertSame(4, $this->device->links()->count());
    }

    public function testNoAutodiscoveryWhenDisabled(): void
    {
        $this->mockAutoDiscover(fn (MockInterface $mock) => $mock->shouldNotReceive('execute'));

        (new DiscoveryProtocols)->discover($this->os(lldp: [
            $this->neighbor(['sysName' => 'unknown', 'managementIp' => '192.0.2.10', 'portId' => 'eth0']),
        ]));

        $this->assertSame(1, $this->device->links()->count());
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function neighbor(array $args): Neighbor
    {
        return new Neighbor(...['protocol' => 'lldp', 'localPortId' => $this->localPort->port_id, ...$args]);
    }

    /**
     * @param  Neighbor[]  $lldp
     * @param  Neighbor[]  $cdp
     */
    private function os(array $lldp = [], array $cdp = []): OS
    {
        $os = Mockery::mock(OS::class);
        $os->shouldReceive('getDevice')->andReturn($this->device);
        $os->shouldReceive('discoverNeighbors')->andReturn(new Collection([...$cdp, ...$lldp]));

        /** @var OS $os */
        return $os;
    }

    private function mockAutoDiscover(callable $expectations): void
    {
        $this->app->instance(AutoDiscoverDevice::class, Mockery::mock(AutoDiscoverDevice::class, $expectations));
    }
}
