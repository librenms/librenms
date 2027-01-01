<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Tests\TestCase;

final class DropNetscalerVserversTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function testMigrationDropsLegacyTableAndMigratesDeviceDisableOverrides(): void
    {
        $netscalerDisabled = Device::factory()->create(['os' => 'netscaler']);
        $netscalerEnabled = Device::factory()->create(['os' => 'netscaler']);
        $otherOsDisabled = Device::factory()->create(['os' => 'ios']);

        $migration = require base_path('database/migrations/2027_01_01_000001_drop_netscaler_vservers_table.php');
        $migration->down();

        $this->assertTrue(Schema::hasTable('netscaler_vservers'));

        DB::table('config')->insert([
            ['config_name' => 'os.pixos.poller_modules.netscaler-vsvr', 'config_value' => 'false'],
            ['config_name' => 'poller_modules.netscaler-vsvr', 'config_value' => 'true'],
        ]);

        DB::table('devices_attribs')->insert([
            ['device_id' => $netscalerDisabled->device_id, 'attrib_type' => 'poll_netscaler-vsvr', 'attrib_value' => '0'],
            ['device_id' => $netscalerEnabled->device_id, 'attrib_type' => 'poll_netscaler-vsvr', 'attrib_value' => '1'],
            ['device_id' => $otherOsDisabled->device_id, 'attrib_type' => 'poll_netscaler-vsvr', 'attrib_value' => '0'],
        ]);

        $migration->up();

        $this->assertFalse(Schema::hasTable('netscaler_vservers'));
        $this->assertNull(DB::table('config')->where('config_name', 'os.netscaler.poller_modules.loadbalancers')->value('config_value'));
        $this->assertNull(DB::table('config')->where('config_name', 'os.pixos.poller_modules.loadbalancers')->value('config_value'));
        $this->assertSame(0, DB::table('config')->where('config_name', 'like', '%netscaler-vsvr%')->count());

        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $netscalerDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $netscalerDisabled->device_id)->where('attrib_type', 'discover_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $netscalerEnabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $otherOsDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame(0, DB::table('devices_attribs')->where('attrib_type', 'poll_netscaler-vsvr')->count());
    }

    public function testMigrationPreservesExplicitDeviceEnablementWhenOsSettingIsFalse(): void
    {
        $netscalerExplicitlyEnabled = Device::factory()->create(['os' => 'netscaler']);
        $netscalerInheritsDisabled = Device::factory()->create(['os' => 'netscaler']);

        DB::table('config')->insert([
            ['config_name' => 'os.netscaler.poller_modules.netscaler-vsvr', 'config_value' => 'false'],
        ]);

        DB::table('devices_attribs')->insert([
            ['device_id' => $netscalerExplicitlyEnabled->device_id, 'attrib_type' => 'poll_netscaler-vsvr', 'attrib_value' => '1'],
            ['device_id' => $netscalerInheritsDisabled->device_id, 'attrib_type' => 'poll_netscaler-vsvr', 'attrib_value' => '0'],
        ]);

        $migration = require base_path('database/migrations/2027_01_01_000001_drop_netscaler_vservers_table.php');
        $migration->up();

        $this->assertSame('false', DB::table('config')->where('config_name', 'os.netscaler.poller_modules.loadbalancers')->value('config_value'));
        $this->assertSame('false', DB::table('config')->where('config_name', 'os.netscaler.discovery_modules.loadbalancers')->value('config_value'));

        $this->assertSame('1', DB::table('devices_attribs')->where('device_id', $netscalerExplicitlyEnabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame('1', DB::table('devices_attribs')->where('device_id', $netscalerExplicitlyEnabled->device_id)->where('attrib_type', 'discover_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $netscalerInheritsDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
    }
}
