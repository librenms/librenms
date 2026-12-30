<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ports', function (Blueprint $table): void {
            $table->index('ifPhysAddress');
        });
    }

    public function down(): void
    {
        Schema::table('ports', function (Blueprint $table): void {
            $table->dropIndex(['ifPhysAddress']);
        });
    }
};
