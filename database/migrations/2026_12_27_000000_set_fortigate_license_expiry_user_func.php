<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * FortiGate license expiry dates were converted to days when polling, now the sensor holds the conversion.
     * Without it, existing sensors poll the day of the month until the next discovery.
     */
    public function up(): void
    {
        DB::table('sensors')
            ->whereIn('device_id', DB::table('devices')->where('os', 'fortigate')->select('device_id'))
            ->where('sensor_class', 'count')
            ->where('sensor_type', 'fortigate')
            ->where('sensor_index', 'like', 'fgLicContractExpiry.%')
            ->whereNull('user_func')
            ->update(['user_func' => LibreNMS\OS\Fortigate::class . '::daysUntil']);
    }

    public function down(): void
    {
        DB::table('sensors')
            ->where('sensor_type', 'fortigate')
            ->where('sensor_index', 'like', 'fgLicContractExpiry.%')
            ->update(['user_func' => null]);
    }
};
