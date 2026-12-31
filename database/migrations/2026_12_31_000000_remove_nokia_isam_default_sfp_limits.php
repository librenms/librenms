<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * SFPs without thresholds got fixed limits that do not fit most optics.
     * Discovery no longer sets them, but it keeps the limits of existing sensors.
     */
    public function up(): void
    {
        DB::table('sensors')
            ->where('sensor_class', 'dbm')
            ->where('sensor_type', 'nokia-isam')
            ->where('sensor_custom', 'No')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $rx) => $rx->where(['sensor_limit_low' => -22, 'sensor_limit_low_warn' => -20, 'sensor_limit_warn' => -5, 'sensor_limit' => -3]))
                ->orWhere(fn (Builder $tx) => $tx->where(['sensor_limit_low' => -9, 'sensor_limit_low_warn' => -8, 'sensor_limit_warn' => -4, 'sensor_limit' => -3])))
            ->update(['sensor_limit_low' => null, 'sensor_limit_low_warn' => null, 'sensor_limit_warn' => null, 'sensor_limit' => null]);
    }

    public function down(): void
    {
        // the fixed limits were wrong, do not restore them
    }
};
