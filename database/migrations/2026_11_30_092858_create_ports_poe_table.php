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
            $table->double('consumption')->nullable();
            $table->double('available')->nullable();
            $table->double('allocated')->nullable();
            $table->double('peak')->nullable();
            $table->unsignedTinyInteger('class')->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('enabled')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ports_poe');
    }
};
