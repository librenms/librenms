<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Traits;

use App\Facades\DeviceCache;
use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use Mockery;

trait FakesSnmpBackend
{
    /**
     * @param  ?\Closure(string, string[], SnmpConfig, SnmpQueryOptions): SnmpResponse  $onGet
     */
    private function fakeSnmpBackend(?\Closure $onGet = null): Mockery\MockInterface&SnmpBackendInterface
    {
        Cache::driver('device')->flush();

        $device = new Device(['hostname' => '192.0.2.1']);
        $device->device_id = 1;
        DeviceCache::fake($device);
        DeviceCache::setPrimary($device->device_id);

        $backend = $this->mock(SnmpBackendInterface::class);
        if (! $onGet instanceof \Closure) {
            $backend->shouldNotReceive('get');
        } else {
            $backend->shouldReceive('get')->andReturnUsing($onGet);
        }

        return $backend;
    }
}
