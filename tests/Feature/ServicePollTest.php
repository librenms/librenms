<?php

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\DBTestCase;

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

    public function testDataSourcesAreKeptWithoutPerformanceData(): void
    {
        $service = $this->service('OK|old=1s');
        $this->poll($service);

        $service->service_param = 'OK';
        $service->save();
        $this->poll($service);

        $this->assertSame(['old'], array_keys(json_decode($service->refresh()->service_ds, true)));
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
        $device = $service->device;
        poll_service($service->refresh()->getAttributes() + [
            'hostname' => $device->hostname,
            'overwrite_ip' => $device->overwrite_ip,
        ]);
    }
}
