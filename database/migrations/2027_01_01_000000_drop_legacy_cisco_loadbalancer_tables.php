<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->migrateLegacyModuleSettings();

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

    private function migrateLegacyModuleSettings(): void
    {
        $osLb = true;
        $osFarms = true;

        if (Schema::hasTable('config')) {
            $acswLb = DB::table('config')->where('config_name', 'os.acsw.poller_modules.cisco-ace-loadbalancer')->value('config_value');
            $acswFarms = DB::table('config')->where('config_name', 'os.acsw.poller_modules.cisco-ace-serverfarms')->value('config_value');

            $osLb = $acswLb === null || json_decode((string) $acswLb) !== false;
            $osFarms = $acswFarms === null || json_decode((string) $acswFarms) !== false;
        }

        $osEnabled = $osLb || $osFarms;

        if (Schema::hasTable('config')) {
            if (! $osEnabled) {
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

        if (! Schema::hasTable('devices_attribs') || ! Schema::hasTable('devices')) {
            return;
        }

        $deviceOverrides = DB::table('devices_attribs')
            ->join('devices', 'devices.device_id', '=', 'devices_attribs.device_id')
            ->where('devices.os', 'acsw')
            ->whereIn('devices_attribs.attrib_type', ['poll_cisco-ace-loadbalancer', 'poll_cisco-ace-serverfarms'])
            ->get(['devices_attribs.device_id', 'devices_attribs.attrib_type', 'devices_attribs.attrib_value'])
            ->groupBy('device_id');

        foreach ($deviceOverrides as $deviceId => $rows) {
            $attrs = $rows->pluck('attrib_value', 'attrib_type')->all();
            $devLb = array_key_exists('poll_cisco-ace-loadbalancer', $attrs)
                ? filter_var($attrs['poll_cisco-ace-loadbalancer'], FILTER_VALIDATE_BOOLEAN)
                : $osLb;
            $devFarms = array_key_exists('poll_cisco-ace-serverfarms', $attrs)
                ? filter_var($attrs['poll_cisco-ace-serverfarms'], FILTER_VALIDATE_BOOLEAN)
                : $osFarms;
            $devEnabled = $devLb || $devFarms;

            if ($devEnabled !== $osEnabled) {
                foreach (['poll_loadbalancers', 'discover_loadbalancers'] as $attribute) {
                    DB::table('devices_attribs')->updateOrInsert(
                        ['device_id' => $deviceId, 'attrib_type' => $attribute],
                        ['attrib_value' => $devEnabled ? '1' : '0'],
                    );
                }
            }
        }

        DB::table('devices_attribs')
            ->whereIn('attrib_type', ['poll_cisco-ace-loadbalancer', 'poll_cisco-ace-serverfarms'])
            ->delete();
    }
};
