<?php

use App\Facades\LibrenmsConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // enable_ports_poe is replaced by the ports-poe poller module setting, which is enabled by default
        if (LibrenmsConfig::has('enable_ports_poe') && ! LibrenmsConfig::get('enable_ports_poe')) {
            LibrenmsConfig::persist('poller_modules.ports-poe', false);
        }

        DB::table('config')->where('config_name', 'enable_ports_poe')->delete();
    }

    public function down(): void
    {
        //
    }
};
