<?php

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Services;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class ServicePollTest extends DBTestCase
{
    use DatabaseTransactions;

    private string $plugins;

    protected function setUp(): void
    {
        parent::setUp();

        // a check plugin that prints its third argument (after -H host) as the check output
        $this->plugins = sys_get_temp_dir() . '/librenms-service-poll-' . getmypid();
        @mkdir($this->plugins);
        file_put_contents("$this->plugins/check_echo", "#!/bin/sh\necho \"\$3\"\n");
        chmod("$this->plugins/check_echo", 0755);
        LibrenmsConfig::set('nagios_plugins', $this->plugins);
        // the graph data is not under test, don't write rrd files
        $this->app->instance('Datastore', Mockery::spy());
    }

    protected function tearDown(): void
    {
        @unlink("$this->plugins/check_echo");
        @rmdir($this->plugins);
        parent::tearDown();
    }

    public function testDataSourcesFollowThePerformanceData(): void
    {
        $service = $this->service('OK|old=1s');

        $this->poll($service);
        $this->assertSame(['old'], array_keys(json_decode($service->refresh()->service_ds, true)));

        $service->service_param = 'OK|new=2s';
        $service->save();
        $this->poll($service);

        $this->assertSame(['new' => ['uom' => 's', 'full_name' => 'new']], json_decode($service->refresh()->service_ds, true));
    }

    public function testRrdDataSourcesAreRenamedWithThePerformanceData(): void
    {
        $service = $this->renamedService('OK|new=1s other=2s');
        $this->fakeRrd($service, exists: true, renameTo: ['old' => 'new']);

        $this->poll($service);

        $this->assertSame(['new', 'other'], $this->graphDataSources($service));
    }

    public function testDataSourcesAreKeptUntilTheRrdRenameWorks(): void
    {
        $service = $this->renamedService('OK|new=1s other=2s');
        $this->fakeRrd($service, exists: true, renameTo: ['old' => 'new'], renamed: false);

        $this->poll($service);

        $this->assertSame(['old', 'other'], $this->graphDataSources($service));
    }

    public function testDataSourcesAreKeptWhileTheRrdHasAnotherNumberOfThem(): void
    {
        $service = $this->renamedService('OK|new=1s');
        $this->fakeRrd($service, exists: true);

        $this->poll($service);

        $this->assertSame(['old', 'other'], $this->graphDataSources($service));
    }

    public function testDataSourcesAreKeptWhileRrdIsDisabled(): void
    {
        $service = $this->renamedService('OK|new=1s other=2s');
        LibrenmsConfig::set('rrd.enable', false);
        Rrd::partialMock()->shouldNotReceive('renameDataSources');

        $this->poll($service);

        $this->assertSame(['old', 'other'], $this->graphDataSources($service));
    }

    public function testDataSourcesOfANewRrdAreStored(): void
    {
        $service = $this->renamedService('OK|new=1s');
        $this->fakeRrd($service, exists: false);

        $this->poll($service);

        $this->assertSame(['new'], $this->graphDataSources($service));
    }

    public function testDataSourcesAreKeptWithoutPerformanceData(): void
    {
        $service = $this->service('OK|old=1s');
        $this->poll($service);

        $service->service_param = 'OK';
        $service->save();
        $this->poll($service);

        $this->assertSame(['old'], array_keys(json_decode($service->refresh()->service_ds, true)));
    }

    /**
     * A service with the data sources old and other, whose check now outputs $output
     */
    private function renamedService(string $output): Service
    {
        $service = $this->service($output);
        $service->service_ds = json_encode(['old' => ['uom' => 's', 'full_name' => 'old'], 'other' => ['uom' => 's', 'full_name' => 'other']]);
        $service->save();

        return $service;
    }

    /**
     * @param  array<string, string>|null  $renameTo  the expected rename, null when no rename is expected
     */
    private function fakeRrd(Service $service, bool $exists, ?array $renameTo = null, bool $renamed = true): void
    {
        LibrenmsConfig::set('rrd.enable', true);
        $rrd = (string) Rrd::name($service->device->hostname, ['services', $service->service_id]);
        $mock = Rrd::partialMock();
        $mock->shouldReceive('checkRrdExists')->withArgs(fn ($path) => (string) $path === $rrd)->andReturn($exists);
        if ($renameTo === null) {
            $mock->shouldNotReceive('renameDataSources');
        } else {
            $mock->shouldReceive('renameDataSources')->once()
                ->withArgs(fn ($path, array $names) => (string) $path === $rrd && $names === $renameTo)
                ->andReturn($renamed);
        }
    }

    /**
     * @return string[]
     */
    private function graphDataSources(Service $service): array
    {
        return array_keys(Services::graphDefinitions($service->refresh())['sources']);
    }

    private function service(string $output): Service
    {
        $device = Device::factory()->create();

        return Service::factory()->for($device)->create([
            'service_type' => 'echo',
            'service_ip' => '192.0.2.1',
            'service_param' => "'$output'",
        ]);
    }

    private function poll(Service $service): void
    {
        // check-services.php passes the device model with the service columns
        $row = Device::query()->select('devices.*', 'services.*')
            ->join('services', 'devices.device_id', '=', 'services.device_id')
            ->where('services.service_id', $service->service_id)
            ->first();
        poll_service($row);
    }
}
