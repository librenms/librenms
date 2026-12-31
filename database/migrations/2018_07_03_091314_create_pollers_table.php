<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pollers', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('poller_name')->unique();
            $table->dateTime('last_polled');
            $table->unsignedInteger('devices');
            $table->double('time_taken');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::drop('pollers');
    }
};
