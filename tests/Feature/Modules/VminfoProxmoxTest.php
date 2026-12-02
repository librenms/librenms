<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use App\Models\User;
use App\Models\Vminfo as VminfoModel;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\PowerState;
use LibreNMS\Enum\ProcessType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\Vminfo;
use LibreNMS\OS;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Util\ModuleList;
use Mockery;

final class VminfoProxmoxTest extends InMemoryDbTestCase
{
    private const string API = 'https://pve.example.com:8006/api2/json/';
    private const string CLUSTER = 'proxmox-abababababababababababababababab';

    private Device $device;
    private DevicePollingMethod $proxmoxMethod;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]); // secret data is encrypted

        $this->device = Device::factory()->create(['os' => 'generic', 'hostname' => 'pve.example.com']);
        $secret = Secret::factory()->create([
            'secret_type' => SecretType::ProxmoxApi,
            'data' => ['token_id' => 'librenms@pve!monitoring', 'token_secret' => 'abc123'],
        ]);
        $this->proxmoxMethod = DevicePollingMethod::factory()->create([
            'device_id' => $this->device->device_id,
            'method_type' => PollingMethodType::ProxmoxApi,
            'secret_id' => $secret->id,
            'affects_availability' => false,
            'settings' => [],
        ]);
        DeviceCache::setPrimary($this->device->device_id);
    }

    private function fakeApi(?string $lock = null): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'name' => 'web', 'status' => 'running'], ['vmid' => 101, 'name' => 'db', 'status' => 'stopped'], ['vmid' => 200, 'status' => 'unknown']]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
            self::API . 'nodes/localhost/qemu/100/agent/get-osinfo' => Http::response(['data' => ['result' => ['pretty-name' => 'Debian GNU/Linux 12 (bookworm)']]]),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [
                [
                    'vmid' => 100, 'name' => 'web', 'cpus' => 2, 'status' => 'running', 'cpu' => 0.25, 'mem' => 1073741824, 'maxmem' => 4294967296,
                    'disk' => 0, 'maxdisk' => 34359738368, 'netin' => 1000, 'netout' => 2000,
                    ...($lock === null ? [] : ['lock' => $lock]),
                    'blockstat' => [
                        'scsi0' => ['rd_bytes' => 100, 'wr_bytes' => 200, 'rd_operations' => 1, 'wr_operations' => 2],
                        'scsi1' => ['rd_bytes' => 10, 'wr_bytes' => 20, 'rd_operations' => 3, 'wr_operations' => 4],
                    ],
                ],
                ['vmid' => 101, 'name' => 'db', 'maxmem' => 2147483648, 'cpus' => 1, 'status' => 'stopped'],
            ]]),
            self::API . 'nodes/localhost/qemu/100/agent/get-fsinfo' => Http::response(['data' => ['result' => [
                ['type' => 'ext4', 'used-bytes' => 500, 'total-bytes' => 1000],
                ['type' => 'tmpfs', 'used-bytes' => 5, 'total-bytes' => 10],
            ]]]),
        ]);
    }

    public function testDiscoverAndPoll(): void
    {
        $this->fakeApi();
        $module = new Vminfo;
        $module->discover($this->os());

        $vms = $this->device->vminfo()->orderBy('vmwVmVMID')->get();
        $this->assertSame(['web', 'db'], $vms->pluck('vmwVmDisplayName')->all());
        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $vms[0]->vmwVmGuestOS);
        $this->assertNull($vms[1]->vmwVmGuestOS);
        $this->assertEquals(4096, $vms[0]->vmwVmMemSize);
        $this->assertSame(PowerState::ON, $vms[0]->vmwVmState);
        $this->assertSame(PowerState::OFF, $vms[1]->vmwVmState);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'PVEAPIToken=librenms@pve!monitoring=abc123'));

        $written = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$written): void {
            $written[$measurement][$tags['id']] = $fields;
        });

        $module->poll($this->os(), $datastore);

        // stopped VMs are not polled
        $this->assertSame(['100'], array_map(strval(...), array_keys($written['vm.cpu'])));
        $this->assertEquals(['usage' => 25], $written['vm.cpu'][100]);
        $this->assertEquals(['used' => 1073741824, 'total' => 4294967296], $written['vm.memory'][100]);
        $this->assertEquals(['used' => 500, 'total' => 1000], $written['vm.disk'][100]); // guest agent, pseudo filesystems skipped
        $this->assertEquals(['in' => 1000, 'out' => 2000], $written['vm.net'][100]);
        $this->assertSame(110, $written['vm.diskio'][100]['read_bytes']);
        $this->assertEquals(['read_bytes' => 110, 'write_bytes' => 220], $written['vm.diskio'][100]);
        $this->assertSame(6, $written['vm.diskops'][100]['write_ops']);
    }

    public function testUsesTheProxmoxPollingMethod(): void
    {
        $this->fakeApi();
        $module = new Vminfo;

        $this->assertTrue($module->shouldDiscover($this->os()));
        $this->assertTrue($module->shouldPoll($this->os())); // a VM may migrate here

        $module->discover($this->os());
        $this->assertTrue($module->shouldPoll($this->os()));

        // no Proxmox polling method
        $this->proxmoxMethod->delete();
        $this->assertFalse($module->shouldDiscover($this->os()));
        $this->assertFalse($module->shouldPoll($this->os()));
    }

    public function testDiscoverySkipsTheAgentAndKeepsTheGuestOsWhileTheVmIsLocked(): void
    {
        $this->fakeApi('backup');
        $vm = $this->createVmOn($this->device, self::CLUSTER, 100);
        $vm->update(['vmwVmGuestOS' => 'Arch Linux']);

        (new Vminfo)->discover($this->os());

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/agent/'));
        $vm->refresh();
        $this->assertSame('Arch Linux', $vm->vmwVmGuestOS);
        $this->assertSame('web', $vm->vmwVmDisplayName);
        $this->assertSame(PowerState::ON, $vm->vmwVmState);
    }

    public function testPollingSkipsTheAgentAndRecordsHostMetricsWhileTheVmIsLocked(): void
    {
        $this->fakeApi('snapshot');
        $this->createVm('proxmox', 100, 'web');
        $written = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$written): void {
            $written[$measurement][$tags['id']] = $fields;
        });

        (new Vminfo)->poll($this->os(), $datastore);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/agent/'));
        $this->assertSame(['usage' => 25.0], $written['vm.cpu'][100]);
        $this->assertSame(['used' => 1073741824, 'total' => 4294967296], $written['vm.memory'][100]);
        $this->assertSame(['used' => 0, 'total' => 34359738368], $written['vm.disk'][100]);
        $this->assertSame(['in' => 1000, 'out' => 2000], $written['vm.net'][100]);
        $this->assertSame(['read_bytes' => 110, 'write_bytes' => 220], $written['vm.diskio'][100]);
        $this->assertSame(6, $written['vm.diskops'][100]['write_ops']);
    }

    public function testOnlySyncsTheVmsOfItsType(): void
    {
        $this->fakeApi();
        $this->createVm('vmware', 5, 'esx-guest'); // from another source
        $this->createVm('proxmox', 999, 'removed');

        (new Vminfo)->discover($this->os());

        $this->assertEqualsCanonicalizing(
            ['-vmware-5', self::CLUSTER . '-proxmox-100', self::CLUSTER . '-proxmox-101'],
            $this->device->vminfo()->get()->map->getCompositeKey()->all()
        );
    }

    public function testProxmoxEnablesTheVminfoModule(): void
    {
        LibrenmsConfig::set('discovery_modules.vminfo', false);
        LibrenmsConfig::set('poller_modules.vminfo', false);
        $modules = new ModuleList;

        $status = $modules->moduleStatus(ProcessType::Discovery, 'vminfo', $this->device);
        $this->assertTrue($status->isEnabled());
        $this->assertSame('by polling method', $status->reason());
        $this->assertTrue($modules->moduleStatus(ProcessType::Poller, 'vminfo', $this->device)->isEnabled());

        // the device setting overrides the polling method
        $this->device->setAttrib('discover_vminfo', false);
        $this->assertFalse($modules->moduleStatus(ProcessType::Discovery, 'vminfo', $this->device)->isEnabled());

        // a disabled method does not enable modules
        $this->proxmoxMethod->update(['enabled' => false]);
        $device = Device::find($this->device->device_id);
        $this->assertFalse($modules->moduleStatus(ProcessType::Poller, 'vminfo', $device)->isEnabled());
    }

    public function testDoesNotRunWhenTheApiCheckFails(): void
    {
        Http::fake(['*' => Http::response(null, 401)]);
        $this->createVm('proxmox', 100, 'web');

        $module = new Vminfo;

        $this->assertFalse($module->shouldDiscover($this->os()));
        $this->assertFalse($module->shouldPoll($this->os()));
    }

    public function testKeepsVmsWhenTheVmListFails(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(null, 403),
        ]);
        $this->createVm('proxmox', 100, 'web');

        (new Vminfo)->discover($this->os());

        $this->assertSame(['web'], $this->device->vminfo()->pluck('vmwVmDisplayName')->all());
        $this->assertSame(1, $this->device->eventlogs()->where('type', 'vminfo')->count());
    }

    public function testSkipsVmsRemovedSinceDiscovery(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [['vmid' => 101, 'status' => 'running', 'cpu' => 0.5]]]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 101, 'status' => 'running']]),
            self::API . 'nodes/localhost/qemu/101/agent/get-fsinfo' => Http::response(null, 500),
        ]);
        $this->createVm('proxmox', 100, 'web');
        $this->createVm('proxmox', 101, 'db');

        $written = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$written): void {
            $written[$measurement][$tags['id']] = $fields;
        });

        (new Vminfo)->poll($this->os(), $datastore);

        $this->assertSame([101], array_keys($written['vm.cpu']));
    }

    public function testPollOnlyMakesOneStatusRequestAndAsksRunningVmAgents(): void
    {
        $this->fakeApi();
        $this->createVm('proxmox', 100, 'web');
        $this->createVm('proxmox', 101, 'db');
        $datastore = Mockery::mock(WriteInterface::class)->shouldIgnoreMissing();

        (new Vminfo)->poll($this->os(), $datastore);

        Http::assertSentCount(6); // the check and cluster, the VM and container lists, the agent of the running VM and the cluster CPU usage
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/status/current'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'qemu/101/agent'));
    }

    public function testAgentRequestsUseTheClientOptions(): void
    {
        $sent = [];
        Http::fake(function (Request $request, array $options) use (&$sent) {
            if (str_contains($request->url(), '/agent/')) {
                $sent[] = ['auth' => $request->header('Authorization')[0] ?? null, 'verify' => $options['verify'] ?? null, 'timeout' => $options['timeout'] ?? null, 'hasProxy' => isset($options['proxy'])];
            }

            if (str_ends_with($request->url(), '/version')) {
                return Http::response(['data' => ['version' => '8.2.4']]);
            }

            return str_ends_with($request->url(), '/certificates/info')
                ? self::rootCa()
                : Http::response(['data' => [['vmid' => 100, 'type' => 'qemu', 'name' => 'web', 'maxmem' => 1048576, 'cpus' => 1, 'status' => 'running']]]);
        });

        (new Vminfo)->discover($this->os());

        $this->assertSame([['auth' => 'PVEAPIToken=librenms@pve!monitoring=abc123', 'verify' => true, 'timeout' => 10, 'hasProxy' => true]], $sent);
    }

    public function testWritesToTheFileTheGraphsRead(): void
    {
        $this->fakeApi();
        $this->createVm('proxmox', 100, 'web');
        $vm = $this->device->vminfo()->first();

        $files = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$files): void {
            $files[$measurement] = RrdNaming::metricName($meta['metric'])->relativePath();
        });

        (new Vminfo)->poll($this->os(), $datastore);

        $this->assertCount(6, $files);
        foreach ($files as $measurement => $file) {
            $this->assertSame(RrdNaming::name(self::CLUSTER, "$measurement-proxmox-100")->relativePath(), $file);
            $this->assertSame($file, RrdNaming::metricName($vm->metricIdentity($measurement))->relativePath());
        }
    }

    private function fakeContainers(): void
    {
        $containers = [
            [
                'vmid' => 126, 'name' => 'test', 'type' => 'lxc', 'status' => 'running', 'cpus' => 1, 'cpu' => 0.5,
                'mem' => 2310144, 'maxmem' => 536870912, 'disk' => 13864960, 'maxdisk' => 8350298112,
                'netin' => 218508, 'netout' => 866, 'diskread' => 5128192, 'diskwrite' => 16384,
            ],
            ['vmid' => 127, 'name' => 'off', 'type' => 'lxc', 'status' => 'stopped', 'cpus' => 2, 'maxmem' => 1073741824],
        ];

        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '9.2.24']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [
                ['vmid' => 100, 'name' => 'web', 'maxmem' => 4294967296, 'cpus' => 2, 'status' => 'stopped'],
            ]]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'name' => 'web', 'maxmem' => 4294967296, 'cpus' => 2, 'status' => 'stopped']], $containers),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => $containers]),
            self::API . 'nodes/localhost/lxc/126/config' => Http::response(['data' => ['ostype' => 'alpine']]),
            self::API . 'nodes/localhost/lxc/127/config' => Http::response(null, 500),
        ]);
    }

    public function testDiscoversContainers(): void
    {
        $this->fakeContainers();

        (new Vminfo)->discover($this->os());

        $containers = $this->device->vminfo()->where('vm_type', 'proxmox-lxc')->orderBy('vmwVmVMID')->get();
        $this->assertSame(['test', 'off'], $containers->pluck('vmwVmDisplayName')->all());
        $this->assertSame(['alpine', null], $containers->pluck('vmwVmGuestOS')->all());
        $this->assertEquals(512, $containers[0]->vmwVmMemSize);
        $this->assertSame(PowerState::ON, $containers[0]->vmwVmState);
        $this->assertSame(PowerState::OFF, $containers[1]->vmwVmState);
        $this->assertSame(1, $this->device->vminfo()->where('vm_type', 'proxmox')->count());
    }

    public function testPollsContainersWithoutTheAgent(): void
    {
        $this->fakeContainers();
        $this->createVm('proxmox-lxc', 126, 'test');
        $this->createVm('proxmox-lxc', 127, 'off');

        $written = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$written): void {
            $written[$measurement][$tags['id']] = $fields;
        });

        (new Vminfo)->poll($this->os(), $datastore);

        $this->assertSame([126], array_keys($written['vm.cpu']));
        $this->assertEquals(['usage' => 50], $written['vm.cpu'][126]);
        $this->assertEquals(['used' => 2310144, 'total' => 536870912], $written['vm.memory'][126]);
        $this->assertEquals(['used' => 13864960, 'total' => 8350298112], $written['vm.disk'][126]);
        $this->assertEquals(['read_bytes' => 5128192, 'write_bytes' => 16384], $written['vm.diskio'][126]);
        $this->assertEquals(['in' => 218508, 'out' => 866], $written['vm.net'][126]);
        $this->assertArrayNotHasKey('vm.diskops', $written);
        $this->assertSame(PowerState::OFF, $this->device->vminfo()->where('vmwVmVMID', 127)->first()->vmwVmState);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/agent/'));
    }

    public function testKeepsTheGuestOsWhenItCanNotBeRead(): void
    {
        $this->fakeApi();
        $this->createVm('proxmox', 101, 'db');
        $this->device->vminfo()->where('vmwVmVMID', 101)->update(['vmwVmGuestOS' => 'Arch Linux']);

        (new Vminfo)->discover($this->os());

        $this->assertSame('Arch Linux', $this->device->vminfo()->where('vmwVmVMID', 101)->first()->vmwVmGuestOS);
    }

    public function testPausedVmIsSuspendedAndHasNoMetricsOrAgentCalls(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [
                ['vmid' => 100, 'name' => 'web', 'maxmem' => 1048576, 'cpus' => 1, 'status' => 'running', 'qmpstatus' => 'paused', 'cpu' => 0.5],
            ]]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'name' => 'web', 'status' => 'running']]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
        ]);
        $module = new Vminfo;

        $module->discover($this->os());
        $this->assertSame(PowerState::SUSPENDED, $this->device->vminfo()->first()->vmwVmState);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');
        $module->poll($this->os(), $datastore);

        $this->assertSame(PowerState::SUSPENDED, $this->device->vminfo()->first()->vmwVmState);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/agent/'));
    }

    public function testTemplatesAreNotDiscovered(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [
                ['vmid' => 100, 'name' => 'web', 'maxmem' => 1048576, 'cpus' => 1, 'status' => 'stopped'],
                ['vmid' => 900, 'name' => 'vm-template', 'maxmem' => 1048576, 'cpus' => 1, 'status' => 'stopped', 'template' => 1],
            ]]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests(
                [['vmid' => 100, 'name' => 'web', 'status' => 'stopped'], ['vmid' => 900, 'name' => 'vm-template', 'status' => 'stopped', 'template' => 1]],
                [['vmid' => 901, 'name' => 'ct-template', 'status' => 'stopped', 'template' => 1]],
            ),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => [
                ['vmid' => 901, 'name' => 'ct-template', 'maxmem' => 1048576, 'cpus' => 1, 'status' => 'stopped', 'template' => 1],
            ]]),
        ]);

        (new Vminfo)->discover($this->os());

        $this->assertSame(['web'], $this->device->vminfo()->pluck('vmwVmDisplayName')->all());
    }

    /**
     * @param  list<array<string, mixed>>  $filesystems
     * @return array<string, mixed>
     */
    private function pollVmDisk(array $filesystems): array
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [['vmid' => 100, 'status' => 'running', 'disk' => 5, 'maxdisk' => 10]]]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'status' => 'running']]),
            self::API . 'nodes/localhost/qemu/100/agent/get-fsinfo' => Http::response(['data' => ['result' => $filesystems]]),
        ]);
        $this->createVm('proxmox', 100, 'web');

        $disk = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields) use (&$disk): void {
            if ($measurement === 'vm.disk') {
                $disk = $fields;
            }
        });

        (new Vminfo)->poll($this->os(), $datastore);

        return $disk;
    }

    public function testFilesystemsWithoutSizesFallBackToTheHost(): void
    {
        $disk = $this->pollVmDisk([
            ['name' => 'vol1', 'mountpoint' => 'System Reserved', 'type' => 'NTFS'],
            ['name' => 'loop0', 'mountpoint' => '/snap/core', 'type' => 'squashfs', 'used-bytes' => 5, 'total-bytes' => 5],
        ]);

        $this->assertEquals(['used' => 5, 'total' => 10], $disk);
    }

    public function testMountsOfOneDeviceAreCountedOnce(): void
    {
        $disk = $this->pollVmDisk([
            ['name' => 'sda1', 'mountpoint' => '/', 'type' => 'btrfs', 'used-bytes' => 100, 'total-bytes' => 1000],
            ['name' => 'sda1', 'mountpoint' => '/home', 'type' => 'btrfs', 'used-bytes' => 100, 'total-bytes' => 1000],
            ['name' => 'sdb1', 'mountpoint' => '/data', 'type' => 'ext4', 'used-bytes' => 20, 'total-bytes' => 200],
        ]);

        $this->assertEquals(['used' => 120, 'total' => 1200], $disk);
    }

    public function testPollUpdatesThePowerState(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [['vmid' => 100, 'status' => 'stopped']]]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'status' => 'stopped']]),
        ]);
        $this->createVm('proxmox', 100, 'web');

        (new Vminfo)->poll($this->os(), Mockery::mock(WriteInterface::class));

        $this->assertSame(PowerState::OFF, $this->device->vminfo()->first()->vmwVmState);
    }

    /**
     * The guest lists of a node measure the CPU per API worker process, a worker that was not asked about a guest before reports 0.
     */
    public function testCpuComesFromTheClusterStatistics(): void
    {
        $this->fakeCpu(self::clusterGuests(
            [['vmid' => 100, 'status' => 'running', 'cpu' => 0.4]],
            [['vmid' => 126, 'status' => 'running', 'cpu' => 0.1]],
        ));

        $cpu = $this->pollCpu();

        $this->assertEquals(['usage' => 40], $cpu[100]);
        $this->assertEquals(['usage' => 10], $cpu[126]);
    }

    public function testCpuOfTheNodeListsIsUsedWithoutClusterStatistics(): void
    {
        $this->fakeCpu(self::clusterGuests([['vmid' => 100, 'status' => 'unknown']])); // no statistics, the container is missing

        $cpu = $this->pollCpu();

        $this->assertEquals(['usage' => 25], $cpu[100]);
        $this->assertEquals(['usage' => 50], $cpu[126]);
    }

    public function testCpuOfTheNodeListsIsUsedWhenTheClusterCanNotBeRead(): void
    {
        $this->fakeCpu(Http::response(null, 500));

        $cpu = $this->pollCpu();

        $this->assertEquals(['usage' => 25], $cpu[100]);
        $this->assertEquals(['usage' => 50], $cpu[126]);
    }

    private function fakeCpu(PromiseInterface $clusterResources): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '9.1.1']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [['vmid' => 100, 'status' => 'running', 'cpu' => 0.25]]]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => [['vmid' => 126, 'type' => 'lxc', 'status' => 'running', 'cpu' => 0.5]]]),
            self::API . 'nodes/localhost/qemu/100/agent/get-fsinfo' => Http::response(null, 500),
            self::API . 'cluster/resources?type=vm' => $clusterResources,
        ]);
        $this->createVm('proxmox', 100, 'web');
        $this->createVm('proxmox-lxc', 126, 'ct');
    }

    /**
     * @return array<int, array<string, mixed>> the CPU fields written per guest id
     */
    private function pollCpu(): array
    {
        $cpu = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$cpu): void {
            if ($measurement === 'vm.cpu') {
                $cpu[$tags['id']] = $fields;
            }
        });

        (new Vminfo)->poll($this->os(), $datastore);

        return $cpu;
    }

    public function testStuckGuestAgentDoesNotFailTheOtherVms(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(['data' => [
                ['vmid' => 100, 'name' => 'web', 'maxmem' => 4294967296, 'cpus' => 2, 'status' => 'running', 'disk' => 5, 'maxdisk' => 10],
            ]]),
            self::API . 'cluster/resources?type=vm' => self::clusterGuests([['vmid' => 100, 'name' => 'web', 'status' => 'running']]),
            self::API . 'nodes/localhost/lxc' => Http::response(['data' => []]),
            self::API . 'nodes/localhost/qemu/100/agent/*' => Http::failedConnection(),
        ]);
        $module = new Vminfo;

        $module->discover($this->os());
        $this->assertNull($this->device->vminfo()->first()->vmwVmGuestOS);

        $written = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags) use (&$written): void {
            $written[$measurement][$tags['id']] = $fields;
        });

        $module->poll($this->os(), $datastore);

        $this->assertEquals(['used' => 5, 'total' => 10], $written['vm.disk'][100]); // hypervisor fallback
    }

    public function testCountersDiscardResetsWhenAVmRestarts(): void
    {
        $this->fakeApi();
        $this->createVm('proxmox', 100, 'web');

        $definitions = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$definitions): void {
            $definitions[$measurement] = (string) $meta['rrd_def'];
        });

        (new Vminfo)->poll($this->os(), $datastore);

        foreach (['vm.net', 'vm.diskio', 'vm.diskops'] as $metric) {
            $this->assertStringContainsString(':DERIVE:', $definitions[$metric]);
            $this->assertStringNotContainsString(':COUNTER:', $definitions[$metric]);
        }
    }

    public function testPollClaimsAVmThatMigratedHere(): void
    {
        $this->fakeApi();
        $other = Device::factory()->create(['hostname' => 'pve2.example.com']);
        $vm = $this->createVmOn($other, self::CLUSTER, 100);
        $metrics = [];
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$metrics): void {
            $metrics[$measurement] = $meta['metric']->group();
        });

        (new Vminfo)->poll($this->os(), $datastore);

        $this->assertSame($this->device->device_id, $vm->refresh()->device_id); // the same row
        $this->assertSame(self::CLUSTER, $metrics['vm.cpu']); // the same files
        $this->assertSame(1, $this->device->eventlogs()->where('message', 'Virtual Machine migrated: migrated from pve2.example.com')->count());
    }

    public function testDiscoveryClaimsAVmThatMigratedHere(): void
    {
        $this->fakeApi();
        $vm = $this->createVmOn(Device::factory()->create(), self::CLUSTER, 100);

        (new Vminfo)->discover($this->os());

        $this->assertSame($this->device->device_id, $vm->refresh()->device_id);
        $this->assertSame('web', $vm->vmwVmDisplayName);
        $this->assertSame(1, VminfoModel::where('vmwVmVMID', 100)->count());
    }

    public function testDoesNotClaimTheVmOfAnotherCluster(): void
    {
        $this->fakeApi();
        $other = Device::factory()->create();
        $vm = $this->createVmOn($other, 'proxmox-another', 100);

        (new Vminfo)->discover($this->os());

        $this->assertSame($other->device_id, $vm->refresh()->device_id);
        $this->assertSame(2, VminfoModel::where('vmwVmVMID', 100)->count());
    }

    public function testAVmOnAnotherNodeIsKeptUntilThatNodeClaimsIt(): void
    {
        $this->fakeApi(); // the cluster also has VM 200, it is not on this node
        $this->createVm('proxmox', 200, 'moved');

        (new Vminfo)->discover($this->os());

        $vm = $this->device->vminfo()->where('vmwVmVMID', 200)->first();
        $this->assertSame('moved', $vm->vmwVmDisplayName);
        $this->assertSame(PowerState::UNKNOWN, $vm->vmwVmState);
    }

    public function testAVmRemovedFromTheClusterIsDeletedFromItsNode(): void
    {
        $this->fakeApi();
        $this->createVm('proxmox', 999, 'removed');

        (new Vminfo)->discover($this->os());

        $this->assertSame(0, VminfoModel::where('vmwVmVMID', 999)->count());
    }

    public function testOnlyDeletesTheVmsOfThisDevice(): void
    {
        $this->fakeApi(); // a token may not see all VMs of the cluster
        $this->createVmOn(Device::factory()->create(), self::CLUSTER, 999);

        (new Vminfo)->discover($this->os());

        $this->assertSame(1, VminfoModel::where('vmwVmVMID', 999)->count());
    }

    public function testAFailingSourceDoesNotStopTheOthers(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(null, 500),
        ]);
        $this->device->update(['os' => 'linux']);
        LibrenmsConfig::set('enable_libvirt', true);
        LibrenmsConfig::set('libvirt_protocols', []); // finds no VMs
        $this->createVm('proxmox', 100, 'web');
        $this->createVm('libvirt', 5, 'removed');

        (new Vminfo)->discover($this->os());

        $this->assertSame([self::CLUSTER . '-proxmox-100'], $this->device->vminfo()->get()->map->getCompositeKey()->all());
    }

    public function testAFailedPollIsLoggedInsteadOfThrown(): void
    {
        Http::fake([
            self::API . 'version' => Http::response(['data' => ['version' => '8.2.4']]),
            self::API . 'nodes/localhost/certificates/info' => self::rootCa(),
            self::API . 'nodes/localhost/qemu?full=1' => Http::response(null, 500),
        ]);
        $this->createVm('proxmox', 100, 'web');
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');

        (new Vminfo)->poll($this->os(), $datastore);

        $this->assertSame(1, $this->device->eventlogs()->where('type', 'vminfo')->count());
    }

    public function testVmsOfSnmpSourcesAreKeptWhenSnmpIsDownAndLibvirtIsEnabled(): void
    {
        $this->proxmoxMethod->delete();
        $this->device->update(['os' => 'linux']);
        LibrenmsConfig::set('enable_libvirt', true);
        LibrenmsConfig::set('libvirt_protocols', []); // finds no VMs
        $this->createVm('vmware', 5, 'esx-guest');
        $this->createVm('xcp-ng', 6, 'xcp-guest');
        $this->createVm('libvirt', 7, 'removed');

        (new Vminfo)->discover($this->os());

        $this->assertEqualsCanonicalizing(['-vmware-5', '-xcp-ng-6'], $this->device->vminfo()->get()->map->getCompositeKey()->all());
    }

    public function testRemovingTheMethodDeletesItsVms(): void
    {
        $this->createVm('proxmox', 100, 'web');
        $this->createVm('proxmox-lxc', 101, 'ct');
        $this->createVm('vmware', 5, 'esx-guest'); // from another source

        $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->deleteJson(route('device.edit.polling.destroy', ['device' => $this->device, 'methodType' => 'proxmox-api']))
            ->assertOk();

        $this->assertSame(['-vmware-5'], $this->device->vminfo()->get()->map->getCompositeKey()->all());
    }

    public function testDisablingTheMethodKeepsItsVms(): void
    {
        $this->proxmoxMethod->update(['enabled' => false]);
        $this->createVm('proxmox', 100, 'web');

        $module = new Vminfo;
        $this->assertFalse($module->shouldDiscover($this->os()));

        $this->assertSame(1, $this->device->vminfo()->count());
    }

    public function testDisablingLibvirtRemovesItsVms(): void
    {
        $this->proxmoxMethod->delete();
        $this->device->update(['os' => 'linux']);
        LibrenmsConfig::set('enable_libvirt', false);
        $this->createVm('libvirt', 5, 'removed');
        $module = new Vminfo;

        $this->assertTrue($module->shouldDiscover($this->os()));
        $module->discover($this->os());

        $this->assertSame(0, $this->device->vminfo()->count());
        $this->assertFalse($module->shouldDiscover($this->os()));
    }

    public function testLibvirtDoesNotNeedSnmp(): void
    {
        $this->proxmoxMethod->delete();
        $this->device->update(['os' => 'linux']);
        $module = new Vminfo;

        LibrenmsConfig::set('enable_libvirt', false);
        $this->assertFalse($module->shouldDiscover($this->os()));

        LibrenmsConfig::set('enable_libvirt', true);
        $this->assertTrue($module->shouldDiscover($this->os()));
    }

    private static function rootCa(): PromiseInterface
    {
        return Http::response(['data' => [
            ['filename' => 'pve-ssl.pem', 'fingerprint' => 'CD:CD'],
            ['filename' => 'pve-root-ca.pem', 'fingerprint' => implode(':', array_fill(0, 32, 'AB'))],
        ]]);
    }

    /**
     * The guest list of the cluster.
     *
     * @param  list<array<string, mixed>>  $vms
     * @param  list<array<string, mixed>>  $containers
     */
    private static function clusterGuests(array $vms, array $containers = []): PromiseInterface
    {
        return Http::response(['data' => [
            ...array_map(fn (array $vm): array => ['type' => 'qemu'] + $vm, $vms),
            ...array_map(fn (array $container): array => ['type' => 'lxc'] + $container, $containers),
        ]]);
    }

    private function createVmOn(Device $device, string $cluster, int $vmId): VminfoModel
    {
        return $device->vminfo()->create([
            'cluster_id' => $cluster,
            'vm_type' => 'proxmox',
            'vmwVmVMID' => $vmId,
            'vmwVmDisplayName' => 'migrated',
            'vmwVmGuestOS' => '',
            'vmwVmMemSize' => 1024,
            'vmwVmCpus' => 1,
            'vmwVmState' => PowerState::ON,
        ]);
    }

    private function createVm(string $type, int $vmId, string $name): void
    {
        $this->device->vminfo()->create([
            'cluster_id' => str_starts_with($type, 'proxmox') ? self::CLUSTER : null,
            'vm_type' => $type,
            'vmwVmVMID' => $vmId,
            'vmwVmDisplayName' => $name,
            'vmwVmGuestOS' => '',
            'vmwVmMemSize' => 1024,
            'vmwVmCpus' => 1,
            'vmwVmState' => PowerState::ON,
        ]);
    }

    private function os(): OS
    {
        // simulate a fresh discovery/poller run
        $device = DeviceCache::refresh($this->device->device_id)->toArray();

        return OS::make($device);
    }
}
