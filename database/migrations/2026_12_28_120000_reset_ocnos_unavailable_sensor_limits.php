<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * OcNOS reports unavailable (-100001) and not applicable (-100002) thresholds.
     * After dividing by 100 or 1000, these were saved as -100.001, -100.002, -1000.01, or -1000.02.
     */
    public function up(): void
    {
        $invalidLimits = [-100.001, -100.002, -1000.01, -1000.02, -100001, -100002];

        foreach (['sensor_limit', 'sensor_limit_warn', 'sensor_limit_low_warn', 'sensor_limit_low'] as $limit) {
            DB::table('sensors')
                ->where('sensor_type', 'ocnos')
                ->where('sensor_custom', 'No')
                ->whereIn($limit, $invalidLimits)
                ->update([$limit => null]);
        }
    }

    public function down(): void
    {
        // the unavailable sentinel limits were invalid, do not restore them
    }
};
