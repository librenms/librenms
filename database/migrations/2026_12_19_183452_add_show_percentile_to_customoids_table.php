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
        Schema::table('customoids', function (Blueprint $table): void {
            $table->boolean('customoid_show_percentile')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customoids', function (Blueprint $table): void {
            $table->dropColumn('customoid_show_percentile');
        });
    }
};
