<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpls_saps', function (Blueprint $table): void {
            $table->unsignedBigInteger('sapIngressOctets')->nullable()->after('sapLastStatusChange');
            $table->unsignedBigInteger('sapEgressOctets')->nullable()->after('sapIngressOctets');
        });
    }

    public function down(): void
    {
        Schema::table('mpls_saps', function (Blueprint $table): void {
            $table->dropColumn(['sapIngressOctets', 'sapEgressOctets']);
        });
    }
};
