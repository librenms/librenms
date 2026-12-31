<?php

use App\Facades\LibrenmsConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // enable_ports_etherlike is replaced by the ports-ethernet-stats poller module setting
        if (LibrenmsConfig::get('enable_ports_etherlike')) {
            LibrenmsConfig::persist('poller_modules.ports-ethernet-stats', true);
        }

        DB::table('config')->where('config_name', 'enable_ports_etherlike')->delete();
    }

    public function down(): void
    {
        //
    }
};
