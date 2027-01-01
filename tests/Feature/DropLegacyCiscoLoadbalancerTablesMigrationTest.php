<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Tests\TestCase;

final class DropLegacyCiscoLoadbalancerTablesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function testMigrationDropsLegacyTablesAndMigratesDeviceDisableOverrides(): void
    {
        $acswBothDisabled = Device::factory()->create(['os' => 'acsw']);
        $acswOneDisabled = Device::factory()->create(['os' => 'acsw']);
        $iosBothDisabled = Device::factory()->create(['os' => 'ios']);

        $migration = require base_path('database/migrations/2027_01_01_000000_drop_legacy_cisco_loadbalancer_tables.php');
        $migration->down();

        $this->assertTrue(Schema::hasTable('loadbalancer_rservers'));
        $this->assertTrue(Schema::hasTable('loadbalancer_vservers'));

        DB::table('config')->insert([
            ['config_name' => 'os.ios.poller_modules.cisco-ace-loadbalancer', 'config_value' => 'false'],
            ['config_name' => 'poller_modules.cisco-ace-loadbalancer', 'config_value' => 'true'],
        ]);

        DB::table('devices_attribs')->insert([
            ['device_id' => $acswBothDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '0'],
            ['device_id' => $acswBothDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-serverfarms', 'attrib_value' => '0'],
            ['device_id' => $acswOneDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '0'],
            ['device_id' => $iosBothDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '0'],
            ['device_id' => $iosBothDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-serverfarms', 'attrib_value' => '0'],
        ]);

        $migration->up();

        $this->assertFalse(Schema::hasTable('loadbalancer_rservers'));
        $this->assertFalse(Schema::hasTable('loadbalancer_vservers'));

        $this->assertNull(DB::table('config')->where('config_name', 'os.acsw.poller_modules.loadbalancers')->value('config_value'));
        $this->assertNull(DB::table('config')->where('config_name', 'os.ios.poller_modules.loadbalancers')->value('config_value'));
        $this->assertSame(0, DB::table('config')->where('config_name', 'like', '%cisco-ace-%')->count());

        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $acswBothDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $acswBothDisabled->device_id)->where('attrib_type', 'discover_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $acswOneDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $iosBothDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame(0, DB::table('devices_attribs')->whereIn('attrib_type', ['poll_cisco-ace-loadbalancer', 'poll_cisco-ace-serverfarms'])->count());
    }

    public function testMigrationPreservesExplicitDeviceEnablementWhenBothOsSettingsAreFalse(): void
    {
        $acswExplicitlyEnabled = Device::factory()->create(['os' => 'acsw']);
        $acswInheritsDisabled = Device::factory()->create(['os' => 'acsw']);

        DB::table('config')->insert([
            ['config_name' => 'os.acsw.poller_modules.cisco-ace-loadbalancer', 'config_value' => 'false'],
            ['config_name' => 'os.acsw.poller_modules.cisco-ace-serverfarms', 'config_value' => 'false'],
        ]);

        DB::table('devices_attribs')->insert([
            ['device_id' => $acswExplicitlyEnabled->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '1'],
            ['device_id' => $acswInheritsDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '0'],
        ]);

        $migration = require base_path('database/migrations/2027_01_01_000000_drop_legacy_cisco_loadbalancer_tables.php');
        $migration->up();

        $this->assertSame('false', DB::table('config')->where('config_name', 'os.acsw.poller_modules.loadbalancers')->value('config_value'));
        $this->assertSame('false', DB::table('config')->where('config_name', 'os.acsw.discovery_modules.loadbalancers')->value('config_value'));

        $this->assertSame('1', DB::table('devices_attribs')->where('device_id', $acswExplicitlyEnabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame('1', DB::table('devices_attribs')->where('device_id', $acswExplicitlyEnabled->device_id)->where('attrib_type', 'discover_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $acswInheritsDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
    }

    public function testMigrationPreservesDisablementWhenSplitAcrossOsAndDeviceSettings(): void
    {
        $acswSplitDisabled = Device::factory()->create(['os' => 'acsw']);
        $acswReenabledAtDevice = Device::factory()->create(['os' => 'acsw']);

        DB::table('config')->insert([
            ['config_name' => 'os.acsw.poller_modules.cisco-ace-loadbalancer', 'config_value' => 'false'],
        ]);

        DB::table('devices_attribs')->insert([
            ['device_id' => $acswSplitDisabled->device_id, 'attrib_type' => 'poll_cisco-ace-serverfarms', 'attrib_value' => '0'],
            ['device_id' => $acswReenabledAtDevice->device_id, 'attrib_type' => 'poll_cisco-ace-loadbalancer', 'attrib_value' => '1'],
            ['device_id' => $acswReenabledAtDevice->device_id, 'attrib_type' => 'poll_cisco-ace-serverfarms', 'attrib_value' => '0'],
        ]);

        $migration = require base_path('database/migrations/2027_01_01_000000_drop_legacy_cisco_loadbalancer_tables.php');
        $migration->up();

        $this->assertNull(DB::table('config')->where('config_name', 'os.acsw.poller_modules.loadbalancers')->value('config_value'));
        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $acswSplitDisabled->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
        $this->assertSame('0', DB::table('devices_attribs')->where('device_id', $acswSplitDisabled->device_id)->where('attrib_type', 'discover_loadbalancers')->value('attrib_value'));
        $this->assertNull(DB::table('devices_attribs')->where('device_id', $acswReenabledAtDevice->device_id)->where('attrib_type', 'poll_loadbalancers')->value('attrib_value'));
    }
}
