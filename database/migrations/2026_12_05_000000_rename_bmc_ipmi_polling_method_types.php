<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('device_polling_methods')->where('method_type', 'bmc')->update(['method_type' => 'bmc_snmp']);
        DB::table('device_polling_methods')->where('method_type', 'ipmi')->update(['method_type' => 'bmc_ipmi']);
    }

    public function down(): void
    {
        DB::table('device_polling_methods')->where('method_type', 'bmc_snmp')->update(['method_type' => 'bmc']);
        DB::table('device_polling_methods')->where('method_type', 'bmc_ipmi')->update(['method_type' => 'ipmi']);
    }
};
