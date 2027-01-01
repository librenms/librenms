<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->migrateModuleSettings();
        $this->migrateDeviceModules();

        Schema::dropIfExists('loadbalancer_rservers');
        Schema::dropIfExists('loadbalancer_vservers');
    }

    public function down(): void
    {
        if (! Schema::hasTable('loadbalancer_rservers')) {
            Schema::create('loadbalancer_rservers', function (Blueprint $table): void {
                $table->increments('rserver_id');
                $table->string('farm_id', 128);
                $table->unsignedInteger('device_id');
                $table->string('StateDescr', 64);
            });
        }

        if (! Schema::hasTable('loadbalancer_vservers')) {
            Schema::create('loadbalancer_vservers', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('classmap_id');
                $table->string('classmap', 128);
                $table->string('serverstate', 64);
                $table->unsignedInteger('device_id')->index();
            });
        }
    }

    private function migrateModuleSettings(): void
    {
        if (! Schema::hasTable('config')) {
            return;
        }

        $acswLb = DB::table('config')->where('config_name', 'os.acsw.poller_modules.cisco-ace-loadbalancer')->value('config_value');
        $acswFarms = DB::table('config')->where('config_name', 'os.acsw.poller_modules.cisco-ace-serverfarms')->value('config_value');

        if ($acswLb !== null && $acswFarms !== null && json_decode((string) $acswLb) === false && json_decode((string) $acswFarms) === false) {
            foreach (['poller_modules', 'discovery_modules'] as $modules) {
                DB::table('config')->updateOrInsert(
                    ['config_name' => "os.acsw.$modules.loadbalancers"],
                    ['config_value' => 'false'],
                );
            }
        }

        DB::table('config')
            ->where('config_name', 'like', '%poller_modules.cisco-ace-loadbalancer')
            ->orWhere('config_name', 'like', '%poller_modules.cisco-ace-serverfarms')
            ->delete();
    }

    private function migrateDeviceModules(): void
    {
        if (! Schema::hasTable('devices_attribs') || ! Schema::hasTable('devices')) {
            return;
        }

        $acswDisabled = DB::table('devices_attribs')
            ->join('devices', 'devices.device_id', '=', 'devices_attribs.device_id')
            ->where('devices.os', 'acsw')
            ->whereIn('devices_attribs.attrib_type', ['poll_cisco-ace-loadbalancer', 'poll_cisco-ace-serverfarms'])
            ->where('devices_attribs.attrib_value', '0')
            ->groupBy('devices_attribs.device_id')
            ->havingRaw('COUNT(DISTINCT devices_attribs.attrib_type) = 2')
            ->pluck('devices_attribs.device_id');

        foreach ($acswDisabled as $deviceId) {
            foreach (['poll_loadbalancers', 'discover_loadbalancers'] as $attribute) {
                DB::table('devices_attribs')->updateOrInsert(
                    ['device_id' => $deviceId, 'attrib_type' => $attribute],
                    ['attrib_value' => '0'],
                );
            }
        }

        DB::table('devices_attribs')
            ->whereIn('attrib_type', ['poll_cisco-ace-loadbalancer', 'poll_cisco-ace-serverfarms'])
            ->delete();
    }
};
