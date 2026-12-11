<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cves', function (Blueprint $table): void {
            $table->string('cve_id', 24)->primary();
            $table->double('cvss_score')->nullable();
            $table->string('severity', 16)->default('unscored');
            $table->text('summary')->nullable();
            $table->date('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('device_cve', function (Blueprint $table): void {
            $table->unsignedInteger('device_id');
            $table->string('cve_id', 24);
            $table->string('matched_version', 128)->nullable();
            $table->timestamps();

            $table->primary(['device_id', 'cve_id']);
            $table->foreign('device_id')->references('device_id')->on('devices')->cascadeOnDelete();
            $table->foreign('cve_id')->references('cve_id')->on('cves')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_cve');
        Schema::dropIfExists('cves');
    }
};
