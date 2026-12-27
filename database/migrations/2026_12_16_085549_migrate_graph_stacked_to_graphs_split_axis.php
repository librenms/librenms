<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $stacked = DB::table('config')->where('config_name', 'webui.graph_stacked')->value('config_value');
        if ($stacked === null) {
            return;
        }

        if (! DB::table('config')->where('config_name', 'graphs.split_axis')->exists()) {
            DB::table('config')->insert([
                'config_name' => 'graphs.split_axis',
                'config_value' => json_encode(! json_decode((string) $stacked)),
            ]);
        }

        DB::table('config')->where('config_name', 'webui.graph_stacked')->delete();
    }

    public function down(): void
    {
        $splitAxis = DB::table('config')->where('config_name', 'graphs.split_axis')->value('config_value');
        if ($splitAxis === null) {
            return;
        }

        if (! DB::table('config')->where('config_name', 'webui.graph_stacked')->exists()) {
            DB::table('config')->insert([
                'config_name' => 'webui.graph_stacked',
                'config_value' => json_encode(! json_decode((string) $splitAxis)),
            ]);
        }

        DB::table('config')->where('config_name', 'graphs.split_axis')->delete();
    }
};
