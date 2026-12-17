<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\View\Components;

use App\Models\Device;
use App\Models\DeviceOutage;
use App\View\Components\Device\Overview\Availability;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use LibreNMS\Tests\DBTestCase;

final class AvailabilityTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testCalculates90DayAvailabilityWithSingleSharedTooltip(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00', 'UTC'));

        try {
            $device = Device::factory()->create([
                'inserted' => Carbon::now()->subDays(10),
            ]);

            $twoDaysAgoStart = Carbon::now()->subDays(2)->startOfDay()->addHours(3)->getTimestamp();
            DeviceOutage::create([
                'device_id' => $device->device_id,
                'going_down' => $twoDaysAgoStart,
                'up_again' => $twoDaysAgoStart + 304,
            ]);

            $yesterdayOutage = Carbon::now()->subDay()->startOfDay()->addHours(18)->getTimestamp();
            DeviceOutage::create([
                'device_id' => $device->device_id,
                'going_down' => $yesterdayOutage,
                'up_again' => null,
            ]);

            $component = new Availability($device);
            $days = $component->availability['days'];

            $this->assertCount(90, $days);

            $this->assertSame('tw:bg-gray-300', $days[0]['color']);
            $this->assertNull($days[0]['outages']);

            $this->assertCount(1, $days[87]['outages']);
            $this->assertStringContainsString('5m 4s', $days[87]['outages'][0]);
            $this->assertStringContainsString('Outage at', $days[87]['outages'][0]);

            $this->assertSame('tw:bg-red-500', $days[88]['color']);
            $this->assertCount(1, $days[88]['outages']);
            $this->assertStringContainsString('6h', $days[88]['outages'][0]);

            $this->assertSame('tw:bg-red-500', $days[89]['color']);
            $this->assertEqualsWithDelta(0.0, $days[89]['availability'], PHP_FLOAT_EPSILON);
            $this->assertCount(1, $days[89]['outages']);
            $this->assertStringContainsString('Outage · 12h', $days[89]['outages'][0]);

            $html = Blade::render('<x-device.overview.availability :device="$device" />', ['device' => $device]);
            $this->assertSame(1, substr_count($html, 'x-data='));
            $this->assertSame(1, substr_count($html, '@scroll.window='));
        } finally {
            Carbon::setTestNow();
        }
    }
}
