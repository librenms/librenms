<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // limits that are unavailable or not applicable were saved as -1000.01, -100.002 and so on
        foreach (['sensor_limit', 'sensor_limit_warn', 'sensor_limit_low_warn', 'sensor_limit_low'] as $limit) {
            DB::table('sensors')
                ->where('sensor_type', 'ocnos')
                ->where('sensor_custom', 'No')
                ->where($limit, '<', -100)
                ->update([$limit => null]);
        }
    }

    public function down(): void
    {
    }
};
