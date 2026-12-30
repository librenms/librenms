<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('ipsec_tunnels', 'vpn_tunnels');

        Schema::table('vpn_tunnels', function (Blueprint $table): void {
            $table->dropUnique('ipsec_tunnels_device_id_peer_addr_unique');
            $table->string('tunnel_index')->default('')->after('device_id');
            $table->unsignedInteger('peer_port')->nullable()->change();
            $table->string('peer_addr', 64)->nullable()->change();
            $table->string('local_addr', 64)->nullable()->change();
            $table->unsignedInteger('local_port')->nullable()->change();
            $table->string('tunnel_name')->nullable()->change();
            $table->string('tunnel_status', 32)->nullable()->change();
            $table->softDeletes();
        });

        // tunnels and their graphs were identified by peer address, the other states are updated by the next poll
        DB::table('vpn_tunnels')->update(['tunnel_index' => DB::raw('peer_addr')]);
        // except on Firebrick, which used the name and stored its own hostname as the local address
        DB::table('vpn_tunnels')
            ->whereIn('device_id', DB::table('devices')->where('os', 'firebrick')->select('device_id'))
            ->update(['tunnel_index' => DB::raw('tunnel_name'), 'local_addr' => null]);
        DB::table('vpn_tunnels')->where('tunnel_status', '!=', 'active')->update(['tunnel_status' => 'unknown']);
        DB::table('vpn_tunnels')->where('peer_port', 0)->update(['peer_port' => null]);
        DB::table('vpn_tunnels')->where('local_port', 0)->update(['local_port' => null]);

        Schema::table('vpn_tunnels', function (Blueprint $table): void {
            $table->string('tunnel_index')->default(null)->change();
            // not unique with tunnel_index, names that only differ by case are the same to the database
            $table->index('device_id');
        });
    }

    public function down(): void
    {
        // several tunnels may have the same peer, they are discovered again
        DB::table('vpn_tunnels')->delete();

        Schema::table('vpn_tunnels', function (Blueprint $table): void {
            $table->dropIndex(['device_id']);
            $table->dropColumn(['tunnel_index', 'deleted_at']);
            $table->unsignedInteger('peer_port')->nullable(false)->change();
            $table->string('peer_addr', 64)->nullable(false)->change();
            $table->string('local_addr', 64)->nullable(false)->change();
            $table->unsignedInteger('local_port')->nullable(false)->change();
            $table->string('tunnel_name', 96)->nullable(false)->change();
            $table->string('tunnel_status', 11)->nullable(false)->change();
            $table->unique(['device_id', 'peer_addr'], 'ipsec_tunnels_device_id_peer_addr_unique');
        });

        Schema::rename('vpn_tunnels', 'ipsec_tunnels');
    }
};
