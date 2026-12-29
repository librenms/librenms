<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ports_poe', function (Blueprint $table): void {
            $table->string('poe_index', 32)->default('')->after('port_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ports_poe', function (Blueprint $table): void {
            $table->dropColumn('poe_index');
        });
    }
};
