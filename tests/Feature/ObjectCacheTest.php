<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use App\Models\WirelessSensor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Util\ObjectCache;

final class ObjectCacheTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testWirelessSensorsReflectsLocaleChangesWhileCached(): void
    {
        $admin = User::factory()->admin()->create();
        $device = Device::factory()->create();
        WirelessSensor::factory()->for($device)->create(['sensor_class' => WirelessSensorType::Frequency]);
        WirelessSensor::factory()->for($device)->create(['sensor_class' => WirelessSensorType::Clients]);

        $this->actingAs($admin);
        Cache::forget('ObjectCache:wireless_sensor_list:' . $admin->user_id);

        $originalLocale = App::getLocale();

        try {
            App::setLocale('en');
            $english = ObjectCache::wirelessSensors();

            $byClassEn = array_column($english, null, 'class');
            $this->assertArrayHasKey('clients', $byClassEn);
            $this->assertArrayHasKey('frequency', $byClassEn);
            $this->assertSame('Clients', $byClassEn['clients']['descr']);
            $this->assertSame('Frequency', $byClassEn['frequency']['descr']);
            $this->assertLessThan(
                array_search('frequency', array_column($english, 'class'), true),
                array_search('clients', array_column($english, 'class'), true),
            );

            App::setLocale('de');
            DB::enableQueryLog();
            DB::flushQueryLog();
            $german = ObjectCache::wirelessSensors();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(0, $queries);

            $byClassDe = array_column($german, null, 'class');
            $this->assertSame('Clienten', $byClassDe['clients']['descr']);
            $this->assertSame('Frequenz', $byClassDe['frequency']['descr']);
        } finally {
            App::setLocale($originalLocale);
            Cache::forget('ObjectCache:wireless_sensor_list:' . $admin->user_id);
        }
    }

    public function testPortCountsUsesBatchedCacheAndReturnsEmptyForEmptyFields(): void
    {
        $admin = User::factory()->admin()->create();
        $device = Device::factory()->create();
        Port::factory()->for($device)->create([
            'ifAdminStatus' => 'up',
            'ifOperStatus' => 'down',
            'deleted' => 0,
            'ignore' => 0,
            'disabled' => 0,
        ]);

        $this->actingAs($admin);
        $this->assertSame([], ObjectCache::portCounts([], $device->device_id));

        $fields = ['total', 'down', 'ignored'];
        foreach ($fields as $field) {
            Cache::forget("ObjectCache:port_{$field}_count:$device->device_id:$admin->user_id");
        }

        $first = ObjectCache::portCounts($fields, $device->device_id);
        $this->assertSame(['total' => 1, 'down' => 1, 'ignored' => 0], $first);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $second = ObjectCache::portCounts($fields, $device->device_id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertCount(0, $queries);
    }
}
