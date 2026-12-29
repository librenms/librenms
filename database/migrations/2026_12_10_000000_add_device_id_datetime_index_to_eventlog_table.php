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
        Schema::table('eventlog', function (Blueprint $table): void {
            $table->index(['device_id', 'datetime']);
            $table->dropIndex(['device_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eventlog', function (Blueprint $table): void {
            $table->index('device_id');
            $table->dropIndex(['device_id', 'datetime']);
        });
    }
};
