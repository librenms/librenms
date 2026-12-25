<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\Icmp\Fping;
use LibreNMS\Data\Source\Icmp\FpingResponse;
use LibreNMS\Data\Source\Icmp\Ping;
use LibreNMS\Enum\MtuFragOption;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Mtu;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;

final class MtuTest extends InMemoryDbTestCase
{
    public function testMtuIsTestedWhenTheDeviceAnswersPing(): void
    {
        $this->mockFping(FpingResponse::artificialUp());
        $ping = Mockery::mock(Ping::class);
        $ping->shouldReceive('testMtu')->once()->with('192.0.2.1', 1500, MtuFragOption::Default, null)->andReturn(false);
        $this->app->instance(Ping::class, $ping);

        $os = $this->os();
        $module = new Mtu;
        $this->assertTrue($module->shouldPoll($os));
        $module->poll($os, Mockery::mock(DataStorageInterface::class));

        $this->assertFalse($os->getDevice()->mtu_status);
    }

    public function testMtuIsNotTestedWhenTheDeviceDoesNotAnswerPing(): void
    {
        $this->mockFping(FpingResponse::artificialDown());

        $this->assertFalse((new Mtu)->shouldPoll($this->os()));
    }

    public function testCleanupClearsFailedStatus(): void
    {
        $device = Device::factory()->create(['mtu_status' => false]);
        $module = new Mtu;

        $this->assertTrue($module->dataExists($device));
        $this->assertSame(1, $module->cleanup($device));
        $this->assertTrue($device->fresh()->mtu_status);
        $this->assertFalse($module->dataExists($device));
    }

    private function mockFping(FpingResponse $response): void
    {
        LibrenmsConfig::set('mtu_options.bytes', 1500);

        $fping = Mockery::mock(Fping::class);
        $fping->shouldReceive('ping')->once()->andReturn($response);
        $this->app->instance(Fping::class, $fping);
    }

    private function os(): OS
    {
        $device = Device::factory()->create(['hostname' => '192.0.2.1', 'os' => 'ping', 'mtu_status' => true]);
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'method_type' => PollingMethodType::Icmp,
            'affects_availability' => true,
        ]);
        DeviceCache::setPrimary($device->device_id);

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }
}
