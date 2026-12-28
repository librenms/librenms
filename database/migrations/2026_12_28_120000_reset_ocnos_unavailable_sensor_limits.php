<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // limits that are not applicable were saved as -100.002, discovery replaces the limits of the sensors
        DB::table('sensors')
            ->where('sensor_type', 'ocnos')
            ->where('sensor_custom', 'No')
            ->whereAny(['sensor_limit', 'sensor_limit_warn', 'sensor_limit_low_warn', 'sensor_limit_low'], '<', -100)
            ->update(['sensor_custom' => 'Reset']);
    }

    public function down(): void
    {
    }
};
