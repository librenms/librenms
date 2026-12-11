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
        Schema::create('users_prefs', function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->string('pref', 32);
            $table->string('value', 128);
            $table->unique(['user_id', 'pref']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::drop('users_prefs');
    }
};
