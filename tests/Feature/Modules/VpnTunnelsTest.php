<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Data\TimeSeries\MetricCollector;
use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\VpnTunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LibreNMS\Alerting\QueryBuilderParser;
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
        $this->fakeWalks(['cipSecTunnelTable' => [
            'cipSecTunIkeTunnelIndex.1' => '7', 'cipSecTunRemoteAddr.1' => 'C0 00 02 01', 'cipSecTunStatus.1' => '1',
            'cipSecTunInOctets.1' => '5', 'cipSecTunHcInOctets.1' => '5000000000', 'cipSecTunInPkts.1' => '10',
            'cipSecTunIkeTunnelIndex.2' => '7', 'cipSecTunRemoteAddr.2' => 'C0 00 02 01', 'cipSecTunStatus.2' => '1',
            'cipSecTunInOctets.2' => '6', 'cipSecTunHcInOctets.2' => '6000000000', 'cipSecTunInPkts.2' => '20',
            // the phase 1 tunnel is gone and there are no high capacity counters
            'cipSecTunIkeTunnelIndex.3' => '9', 'cipSecTunRemoteAddr.3' => 'C0 00 02 03', 'cipSecTunStatus.3' => '1',
            'cipSecTunInOctets.3' => '300', 'cipSecTunInPkts.3' => '30',
        ], 'cikeTunRemoteValue' => ['cikeTunRemoteValue.7' => '192.000.002.001']]);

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

    public function testCiscoTunnelsThatOutliveTheirPhase1TunnelKeepTheirIdentity(): void
    {
        $os = $this->os('asa', 'asa');
        $tunnels = [
            'cipSecTunIkeTunnelIndex.1' => '6', 'cipSecTunRemoteAddr.1' => 'C0 00 02 01', 'cipSecTunStatus.1' => '1', 'cipSecTunInOctets.1' => '5',
            'cipSecTunIkeTunnelIndex.2' => '7', 'cipSecTunRemoteAddr.2' => 'C0 00 02 01', 'cipSecTunStatus.2' => '1', 'cipSecTunInOctets.2' => '6',
        ];

        $this->fakeWalks(['cipSecTunnelTable' => $tunnels, 'cikeTunRemoteValue' => ['cikeTunRemoteValue.7' => 'branch.example.com']]);
        $this->assertSame(11, $this->pollDevice($os)['branch.example.com']['TunInOctets']);

        $this->fakeWalks(['cipSecTunnelTable' => $tunnels]);
        $this->assertSame(['branch.example.com'], array_keys($this->pollDevice($os)));
        $this->assertSame(['branch.example.com' => VpnTunnelStatus::Active], $this->statuses($os));
    }

    public function testCiscoTunnelsFoundWithoutAPhase1TunnelKeepTheirIdentity(): void
    {
        $os = $this->os('asa', 'asa');
        $tunnels = ['cipSecTunIkeTunnelIndex.1' => '6', 'cipSecTunRemoteAddr.1' => 'C0 00 02 01', 'cipSecTunStatus.1' => '1', 'cipSecTunInOctets.1' => '5'];

        $this->fakeWalks(['cipSecTunnelTable' => $tunnels]);
        $this->assertSame(['192.0.2.1'], array_keys($this->pollDevice($os)));

        $tunnels += ['cipSecTunIkeTunnelIndex.2' => '7', 'cipSecTunRemoteAddr.2' => 'C0 00 02 02', 'cipSecTunStatus.2' => '1', 'cipSecTunInOctets.2' => '6'];
        $this->fakeWalks(['cipSecTunnelTable' => $tunnels, 'cikeTunRemoteValue' => ['cikeTunRemoteValue.6' => 'branch.example.com', 'cikeTunRemoteValue.7' => 'other.example.com']]);
        $this->assertSame(['192.0.2.1' => 5, 'other.example.com' => 6], array_map(fn (array $fields): ?int => $fields['TunInOctets'], $this->pollDevice($os)));
        $this->assertSame(['192.0.2.1' => VpnTunnelStatus::Active, 'other.example.com' => VpnTunnelStatus::Active], $this->statuses($os));
    }

    public function testFortigateRowsWithTheSameNamesAreOneTunnel(): void
    {
        $os = $this->os('fortigate', 'fortigate_vm01');
        $rows = [];
        // names that only differ by case are different tunnels
        foreach ([['Branch', '5', '2'], ['Branch', '6', '1'], ['branch', '7', '1']] as $i => [$name, $octets, $status]) {
            $rows += [
                "fgVpnTunEntPhase1Name.$i.1" => $name, "fgVpnTunEntPhase2Name.$i.1" => 'lan', "fgVpnTunEntVdom.$i.1" => '1',
                "fgVpnTunEntInOctets.$i.1" => $octets, "fgVpnTunEntOutOctets.$i.1" => '1', "fgVpnTunEntStatus.$i.1" => $status,
            ];
        }
        $this->fakeWalks(['fgVpnTunEntPhase1Name' => $rows]);

        $writes = $this->pollDevice($os);

        $this->assertSame(['1.Branch.lan' => VpnTunnelStatus::Active, '1.branch.lan' => VpnTunnelStatus::Down], $this->statuses($os));
        $this->assertSame(11, $writes['1.Branch.lan']['TunInOctets']);
        $this->assertSame(7, $writes['1.branch.lan']['TunInOctets']);
    }

    public function testJunosTunnelsKeepTrafficCountersAndAreDownWithoutASecurityAssociation(): void
    {
        $os = $this->os('junos', 'junos_srx345');
        $placeholder = VpnTunnel::factory()->for($os->getDevice())->create(['tunnel_index' => '198.51.100.2.V-IKEV1', 'tunnel_status' => VpnTunnelStatus::Active]);

        $writes = [];
        $module = new VpnTunnels;
        $module->poll($os, $this->collectWrites($writes));

        $this->assertSame(VpnTunnelStatus::Down, $placeholder->refresh()->tunnel_status);
        $this->assertSame(
            ['TunInOctets' => 1260, 'TunOutOctets' => 330252, 'TunInPkts' => 15, 'TunOutPkts' => 2117],
            $writes['198.51.100.2.V-IKEV1'],
        );

        $module->discover($os);
        $this->assertSame([
            '198.51.100.1.V-IKEV2' => VpnTunnelStatus::Active,
            '198.51.100.2.V-IKEV1' => VpnTunnelStatus::Down,
            '198.51.100.3.V-MULTITS.TS-A' => VpnTunnelStatus::Active,
            '198.51.100.3.V-MULTITS.TS-B' => VpnTunnelStatus::Active,
            '198.51.100.4.V-POLICY' => VpnTunnelStatus::Active,
        ], $this->statuses($os));
    }

    public function testJunosSecurityAssociationsInAnUnknownStateAreNotUp(): void
    {
        $os = $this->os('junos', 'junos_srx345');
        $this->fakeWalks([
            'jnxIpSecTunMonVpnName' => [
                'jnxIpSecTunMonVpnName.1.4.198.51.100.1.10' => 'EXPIRING',
                'jnxIpSecTunMonVpnName.1.4.198.51.100.2.11' => 'UNKNOWN',
            ],
            'jnxIpSecSaMonState' => [
                'jnxIpSecSaMonState.1.4.198.51.100.1.10.1' => '2',
                'jnxIpSecSaMonState.1.4.198.51.100.2.11.1' => '0',
            ],
        ]);

        new VpnTunnels()->discover($os);

        $this->assertSame(['198.51.100.1.EXPIRING' => VpnTunnelStatus::Active], $this->statuses($os));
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

        $this->assertTrue($module->shouldDiscover($os));
        $module->discover($os);
        $this->assertFalse($module->shouldPoll($os));

        $os->tunnels = ['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active];
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));
        $this->assertSame(['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active], $this->statuses($os));

        // tunnels that are not reported are down, new ones wait for discovery
        $os->tunnels = ['a' => VpnTunnelStatus::Idle, 'c' => VpnTunnelStatus::Active];
        $module->poll($os, $datastore);
        $this->assertSame(['a' => VpnTunnelStatus::Idle, 'b' => VpnTunnelStatus::Down], $this->statuses($os));

        // a device that does not answer keeps its tunnels
        $os->tunnels = null;
        $module->poll($os, $datastore);
        $module->discover($os);
        $this->assertSame(['a' => VpnTunnelStatus::Idle, 'b' => VpnTunnelStatus::Down], $this->statuses($os));

        $os->tunnels = ['a' => VpnTunnelStatus::Active, 'c' => VpnTunnelStatus::Active];
        $module->discover($os);
        $this->assertSame(['a' => VpnTunnelStatus::Active, 'c' => VpnTunnelStatus::Active], $this->statuses($os));

        // removed tunnels are kept, but do not match alert rules
        $removed = VpnTunnel::onlyTrashed()->whereBelongsTo($os->getDevice())->sole();
        $this->assertSame('b', $removed->tunnel_index);
        $rule = QueryBuilderParser::fromJson(['condition' => 'AND', 'rules' => [
            ['field' => 'vpn_tunnels.tunnel_status', 'operator' => 'not_equal', 'value' => 'active'],
        ]])->toSql();
        $this->assertSame([], DB::select($rule, [$os->getDeviceId()]));

        $os->tunnels = ['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active];
        $module->discover($os);
        $this->assertSame(['a' => VpnTunnelStatus::Active, 'b' => VpnTunnelStatus::Active], $this->statuses($os));
        $this->assertNotSoftDeleted($removed);

        $this->assertSame(3, $module->cleanup($os->getDevice()));
        $this->assertModelExists($otherDeviceTunnel);
    }

    public function testTunnelsRemovedLongAgoAreCleanedUp(): void
    {
        $tunnels = VpnTunnel::factory()->for(Device::factory());
        $old = $tunnels->create(['deleted_at' => now()->subDays(31)]);
        $recent = $tunnels->create(['deleted_at' => now()->subDays(29)]);
        $current = $tunnels->create();

        LibrenmsConfig::set('vpn_tunnels_purge', 0);
        $this->artisan('maintenance:cleanup-vpn-tunnels')->assertSuccessful();
        $this->assertModelExists($old);

        LibrenmsConfig::set('vpn_tunnels_purge', 30);
        $this->artisan('maintenance:cleanup-vpn-tunnels')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($current);
    }

    /**
     * @return array<string, VpnTunnelStatus> by tunnel_index
     */
    private function statuses(OS $os): array
    {
        return $os->getDevice()->vpnTunnels()->pluck('tunnel_status', 'tunnel_index')->sortKeys()->all();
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
            $this->assertSame(array_keys($fields), array_map(fn (string $ds): string => explode(':', $ds)[1], $meta['rrd_def']->getArguments()));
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
     * @param  array<string, array<string, string>>  $walks  the answer to each walk by the first object it asks for
     */
    private function fakeWalks(array $walks): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('hideMib', 'numericIndex')->andReturnSelf();
        $query->shouldReceive('walk')->andReturnUsing(fn (array|string $oids): SnmpResponse => new SnmpResponse($walks[Str::after(Arr::wrap($oids)[0], '::')] ?? []));
        $this->app->instance(SnmpQueryBuilder::class, $query);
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
