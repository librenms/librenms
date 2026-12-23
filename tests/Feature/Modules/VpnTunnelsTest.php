<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Data\TimeSeries\MetricCollector;
use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\VpnTunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\Modules\VpnTunnels;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Tests\Mocks\SnmprecSnmpBackend;
use Mockery;

final class VpnTunnelsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testCiscoCountersOfAllTunnelsToAPeerAreAddedUpInTheOrderOfExistingFiles(): void
    {
        $os = $this->os('asa', 'asa');
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('hideMib')->andReturnSelf();
        $query->shouldReceive('walk')->with('CISCO-IPSEC-FLOW-MONITOR-MIB::cipSecTunnelTable')->andReturn(new SnmpResponse([
            'cipSecTunIkeTunnelIndex.1' => '7', 'cipSecTunRemoteAddr.1' => 'C0 00 02 01', 'cipSecTunStatus.1' => '1',
            'cipSecTunInOctets.1' => '5', 'cipSecTunHcInOctets.1' => '5000000000', 'cipSecTunInPkts.1' => '10',
            'cipSecTunIkeTunnelIndex.2' => '7', 'cipSecTunRemoteAddr.2' => 'C0 00 02 01', 'cipSecTunStatus.2' => '1',
            'cipSecTunInOctets.2' => '6', 'cipSecTunHcInOctets.2' => '6000000000', 'cipSecTunInPkts.2' => '20',
            // the phase 1 tunnel is gone and there are no high capacity counters
            'cipSecTunIkeTunnelIndex.3' => '9', 'cipSecTunRemoteAddr.3' => 'C0 00 02 03', 'cipSecTunStatus.3' => '1',
            'cipSecTunInOctets.3' => '300', 'cipSecTunInPkts.3' => '30',
        ]));
        $query->shouldReceive('walk')->andReturn(new SnmpResponse(['cikeTunRemoteValue.7' => '192.000.002.001']));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $writes = $this->pollDevice($os);

        // existing files are named after the identity of the peer, as the device writes it
        $this->assertSame(['192.000.002.001', '192.0.2.3'], array_keys($writes));
        $this->assertSame('192.0.2.1', $os->getDevice()->vpnTunnels()->where('tunnel_index', '192.000.002.001')->value('peer_addr'));
        $this->assertSame([
            'TunInOctets', 'TunInDecompOctets', 'TunInPkts', 'TunInDropPkts', 'TunInReplayDropPkts', 'TunInAuths',
            'TunInAuthFails', 'TunInDecrypts', 'TunInDecryptFails', 'TunOutOctets', 'TunOutUncompOctets', 'TunOutPkts',
            'TunOutDropPkts', 'TunOutAuths', 'TunOutAuthFails', 'TunOutEncrypts', 'TunOutEncryptFails',
        ], array_keys($writes['192.000.002.001']));
        $this->assertSame(11000000000, $writes['192.000.002.001']['TunInOctets']);
        $this->assertSame(30, $writes['192.000.002.001']['TunInPkts']);
        $this->assertSame(300, $writes['192.0.2.3']['TunInOctets']);
    }

    public function testJunosTunnelsKeepTrafficCountersAndAreDownWithoutASecurityAssociation(): void
    {
        $os = $this->os('junos', 'junos_srx345');
        $placeholder = VpnTunnel::factory()->for($os->getDevice())->create(['tunnel_index' => '1.4.198.51.100.2.131074', 'tunnel_status' => VpnTunnelStatus::Active]);

        $writes = [];
        $module = new VpnTunnels;
        $module->poll($os, $this->collectWrites($writes));

        $this->assertSame(VpnTunnelStatus::Down, $placeholder->refresh()->tunnel_status);
        $this->assertSame(
            ['TunInOctets' => 1260, 'TunOutOctets' => 330252, 'TunInPkts' => 15, 'TunOutPkts' => 2117],
            $writes['1.4.198.51.100.2.131074'],
        );

        $module->discover($os);
        $this->assertSame(VpnTunnelStatus::Down, $placeholder->refresh()->tunnel_status);
        $this->assertSame('V-IKEV1', $placeholder->tunnel_name);
        $this->assertFalse($os->getDevice()->vpnTunnels()->where('tunnel_index', '1.4.198.51.100.3.4')->exists());
    }

    public function testPacketsAreUnknownWhenTheDeviceOnlyCountsOctets(): void
    {
        $writes = $this->pollDevice($this->os('fortigate', 'fortigate_vm01'));

        $this->assertCount(5, $writes);
        $this->assertSame(['TunInOctets', 'TunOutOctets', 'TunInPkts', 'TunOutPkts'], array_keys($writes['1.ipv4tunnel.ipv4tunnel']));
        $this->assertIsInt($writes['1.ipv4tunnel.ipv4tunnel']['TunInOctets']);
        $this->assertNull($writes['1.ipv4tunnel.ipv4tunnel']['TunInPkts']);
    }

    public function testDiscoveryFindsTheTunnelsThatPollingUpdates(): void
    {
        $os = new class($this->deviceArray('firebrick', 'firebrick_6000')) extends OS implements VpnTunnelDiscovery, VpnTunnelPolling
        {
            /** @var array<string, VpnTunnelStatus>|null */
            public ?array $tunnels = [];

            /**
             * @param  array<string, mixed>  $device
             */
            public function __construct(array $device)
            {
                parent::__construct($device);
            }

            public function discoverVpnTunnels(): Collection
            {
                return $this->statuses()->map(fn (VpnTunnelStatus $status, string $index): VpnTunnel => new VpnTunnel([
                    'tunnel_index' => $index,
                    'tunnel_status' => $status,
                ]))->values();
            }

            public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
            {
                return $this->statuses();
            }

            /**
             * @return Collection<string, VpnTunnelStatus>
             */
            private function statuses(): Collection
            {
                return collect($this->tunnels ?? throw new SnmpConnectionException('Timeout'));
            }
        };
        $otherDeviceTunnel = VpnTunnel::factory()->for(Device::factory())->create();
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        $module = new VpnTunnels;
        $stored = fn (): array => $os->getDevice()->vpnTunnels()->orderBy('tunnel_index')->get()
            ->mapWithKeys(fn (VpnTunnel $tunnel): array => [$tunnel->tunnel_index => $tunnel->tunnel_status])->all();

        $this->assertTrue($module->shouldDiscover($os));
        $module->discover($os);
        $this->assertFalse($module->shouldPoll($os));

        $os->tunnels = ['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active];
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));
        $this->assertSame(['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active], $stored());

        // tunnels that are not reported are down, new ones wait for discovery
        $os->tunnels = ['a' => VpnTunnelStatus::Idle, 'c' => VpnTunnelStatus::Active];
        $module->poll($os, $datastore);
        $this->assertSame(['a' => VpnTunnelStatus::Idle, 'b' => VpnTunnelStatus::Down], $stored());

        // a device that does not answer keeps its tunnels
        $os->tunnels = null;
        $module->poll($os, $datastore);
        $module->discover($os);
        $this->assertSame(['a' => VpnTunnelStatus::Idle, 'b' => VpnTunnelStatus::Down], $stored());

        $os->tunnels = ['a' => VpnTunnelStatus::Active, 'c' => VpnTunnelStatus::Active];
        $module->discover($os);
        $this->assertSame(['a' => VpnTunnelStatus::Active, 'c' => VpnTunnelStatus::Active], $stored());

        $this->assertSame(2, $module->cleanup($os->getDevice()));
        $this->assertModelExists($otherDeviceTunnel);
    }

    /**
     * @return array<string, array<string, int|null>> the written fields by tunnel_index
     */
    private function pollDevice(OS $os): array
    {
        $writes = [];
        $module = new VpnTunnels;
        $module->discover($os);
        $module->poll($os, $this->collectWrites($writes));

        return $writes;
    }

    /**
     * @param  array<string, array<string, int|null>>  $writes
     */
    private function collectWrites(array &$writes): WriteInterface
    {
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$writes): void {
            foreach (array_keys($fields) as $field) {
                $this->assertTrue($meta['rrd_def']->isValidDataset($field), "$field is not a dataset of the rrd");
            }
            $writes[$tags['index']] = $fields;
        });

        return $datastore;
    }

    private function os(string $osName, string $snmprec): OS
    {
        $device = $this->deviceArray($osName, $snmprec);

        return OS::make($device);
    }

    /**
     * @return array<string, mixed>
     */
    private function deviceArray(string $osName, string $snmprec): array
    {
        $this->app->bind(SnmpBackendInterface::class, SnmprecSnmpBackend::class);
        $device = Device::factory()->create(['hostname' => $snmprec, 'os' => $osName]);
        DevicePollingMethod::factory()->for($device)->create();
        DeviceCache::setPrimary($device->device_id);

        return DeviceCache::refresh($device->device_id)->toArray();
    }
}
