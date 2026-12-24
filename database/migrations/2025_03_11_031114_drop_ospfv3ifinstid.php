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
        Schema::table('ospfv3_ports', function (Blueprint $table): void {
            $table->dropColumn('ospfv3IfInstId');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ospfv3_ports', function (Blueprint $table): void {
            $table->integer('ospfv3IfInstId')->after('ospfv3IfIndex');
        });
    }
};
