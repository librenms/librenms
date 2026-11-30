<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ports_poe', function (Blueprint $table): void {
            $table->unsignedInteger('port_id')->primary();
            $table->foreign('port_id')->references('port_id')->on('ports')->cascadeOnDelete();
            $table->double('consumption_mw')->nullable();
            $table->double('available_mw')->nullable();
            $table->double('allocated_mw')->nullable();
            $table->double('peak_mw')->nullable();
            $table->string('status', 32)->nullable();
            $table->timestamp('sampled_at');
            $table->boolean('enabled')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ports_poe');
    }
};
