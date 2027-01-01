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

        Schema::dropIfExists('netscaler_vservers');
    }

    public function down(): void
    {
        if (! Schema::hasTable('netscaler_vservers')) {
            Schema::create('netscaler_vservers', function (Blueprint $table): void {
                $table->increments('vsvr_id');
                $table->unsignedInteger('device_id');
                $table->string('vsvr_name', 128);
                $table->string('vsvr_ip', 128);
                $table->integer('vsvr_port');
                $table->string('vsvr_type', 64);
                $table->string('vsvr_state', 32);
                $table->integer('vsvr_clients');
                $table->integer('vsvr_server');
                $table->integer('vsvr_req_rate');
                $table->integer('vsvr_bps_in');
                $table->integer('vsvr_bps_out');
            });
        }
    }

    private function migrateLegacyModuleSettings(): void
    {
        $osEnabled = true;

        if (Schema::hasTable('config')) {
            $osSetting = DB::table('config')
                ->where('config_name', 'os.netscaler.poller_modules.netscaler-vsvr')
                ->value('config_value');

            if ($osSetting !== null && json_decode((string) $osSetting) === false) {
                $osEnabled = false;
                foreach (['poller_modules', 'discovery_modules'] as $modules) {
                    DB::table('config')->updateOrInsert(
                        ['config_name' => "os.netscaler.$modules.loadbalancers"],
                        ['config_value' => 'false'],
                    );
                }
            }

            DB::table('config')
                ->where('config_name', 'like', '%poller_modules.netscaler-vsvr')
                ->delete();
        }

        if (! Schema::hasTable('devices_attribs') || ! Schema::hasTable('devices')) {
            return;
        }

        $deviceOverrides = DB::table('devices_attribs')
            ->join('devices', 'devices.device_id', '=', 'devices_attribs.device_id')
            ->where('devices.os', 'netscaler')
            ->where('devices_attribs.attrib_type', 'poll_netscaler-vsvr')
            ->pluck('devices_attribs.attrib_value', 'devices_attribs.device_id');

        foreach ($deviceOverrides as $deviceId => $value) {
            $devEnabled = filter_var($value, FILTER_VALIDATE_BOOLEAN);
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
            ->where('attrib_type', 'poll_netscaler-vsvr')
            ->delete();
    }
};
