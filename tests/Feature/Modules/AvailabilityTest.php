<?php

declare(strict_types=1);

/**
 * AvailabilityTest.php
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

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Availability as AvailabilityModel;
use App\Models\DeviceOutage;
use App\Models\DevicePollingMethod;
use Illuminate\Support\Facades\DB;
use LibreNMS\Device\Availability as DeviceAvailability;
use LibreNMS\Data\Source\Icmp\Fping;
use LibreNMS\Data\Source\Icmp\FpingResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Modules\Availability;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;
use Mockery\MockInterface;

final class AvailabilityTest extends InMemoryDbTestCase
{
    public function testPollingMethodsAreTheMethodsThatAffectAvailability(): void
    {
        $device = Device::factory()->create();
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Icmp, 'affects_availability' => true]);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp, 'affects_availability' => true, 'enabled' => false]);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::UnixAgent, 'affects_availability' => false]);

        $this->assertSame([PollingMethodType::Icmp, PollingMethodType::Snmp], (new Availability)->pollingMethods($device));
    }

    public function testMtuIsTestedWhenTheDeviceAnswersPing(): void
    {
        $fping = $this->mockFping(FpingResponse::artificialUp());
        $fping->shouldReceive('testMtu')->once()->with('192.0.2.1', 1500, null)->andReturn(false);

        $os = $this->os();
        (new Availability)->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $this->assertFalse($os->getDevice()->mtu_status);
    }

    public function testMtuIsNotTestedWhenTheDeviceDoesNotAnswerPing(): void
    {
        $fping = $this->mockFping(FpingResponse::artificialDown());
        $fping->shouldNotReceive('testMtu');

        $os = $this->os();
        (new Availability)->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $this->assertFalse($os->getDevice()->isDirty('mtu_status'));
    }

    public function testEachDurationIsCalculatedFromTheOutages(): void
    {
        $os = $this->pollableOs();
        $now = time();
        DeviceOutage::create(['device_id' => $os->getDeviceId(), 'going_down' => $now - 10800, 'up_again' => $now - 7200]); // 1 hour
        DeviceOutage::create(['device_id' => $os->getDeviceId(), 'going_down' => $now - 950400, 'up_again' => $now - 864000]); // 1 day, 10 days ago

        (new Availability)->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $expected = [86400 => 95.833, 604800 => 99.405, 2592000 => 96.528, 31536000 => 99.715];
        $this->assertSame($expected, $this->storedAvailability($os));
        foreach ($expected as $duration => $percent) {
            $this->assertSame($percent, DeviceAvailability::availability($os->getDevice(), $duration));
        }
    }

    public function testUnchangedAvailabilityIsNotWrittenAgain(): void
    {
        $os = $this->pollableOs();
        $module = new Availability;
        $datastore = Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing();
        $module->poll($os, $datastore);

        DB::enableQueryLog();
        $module->poll($os, $datastore);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([], preg_grep('/^(insert|update|delete)/i', $queries), 'nothing changed, nothing is written');
        $this->assertCount(2, $queries, 'the outages and the availability rows are read once');
        $this->assertSame([86400 => 100.0, 604800 => 100.0, 2592000 => 100.0, 31536000 => 100.0], $this->storedAvailability($os));
    }

    public function testRowsOfDurationsNoLongerGraphedAreRemoved(): void
    {
        $os = $this->pollableOs();
        AvailabilityModel::create(['device_id' => $os->getDeviceId(), 'duration' => 3600, 'availability_perc' => 50]);
        AvailabilityModel::create(['device_id' => $os->getDeviceId(), 'duration' => 86400, 'availability_perc' => 50]);

        (new Availability)->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $this->assertSame([86400 => 100.0, 604800 => 100.0, 2592000 => 100.0, 31536000 => 100.0], $this->storedAvailability($os));
        $this->assertSame(4, AvailabilityModel::where('device_id', $os->getDeviceId())->count());
    }

    public function testDurationsConfiguredTwiceAreStoredOnce(): void
    {
        $os = $this->pollableOs();
        LibrenmsConfig::set('graphing.availability', [86400, 86400, 604800]);

        (new Availability)->poll($os, Mockery::mock(DataStorageInterface::class)->shouldIgnoreMissing());

        $this->assertSame([86400 => 100.0, 604800 => 100.0], $this->storedAvailability($os));
    }

    /**
     * A device that is up, added two years ago, polled for the default durations without the MTU test
     */
    private function pollableOs(): OS
    {
        LibrenmsConfig::set('graphing.availability', [86400, 604800, 2592000, 31536000]);
        $fping = Mockery::mock(Fping::class);
        $fping->shouldReceive('ping')->andReturn(FpingResponse::artificialDown());
        $fping->shouldNotReceive('testMtu');
        $this->app->instance(Fping::class, $fping);

        $os = $this->os();
        $os->getDevice()->forceFill(['status' => 1, 'inserted' => now()->subYears(2)])->save();

        return $os;
    }

    /**
     * @return array<int, float>
     */
    private function storedAvailability(OS $os): array
    {
        return AvailabilityModel::where('device_id', $os->getDeviceId())->orderBy('duration')->pluck('availability_perc', 'duration')
            ->map(fn ($percent): float => (float) $percent)->all();
    }

    private function mockFping(FpingResponse $response): Fping&MockInterface
    {
        LibrenmsConfig::set('mtu_options.bytes', 1500);

        $fping = Mockery::mock(Fping::class);
        $fping->shouldReceive('ping')->once()->andReturn($response);
        $this->app->instance(Fping::class, $fping);

        return $fping;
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
