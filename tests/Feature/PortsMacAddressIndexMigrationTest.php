<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Tests\DBTestCase;

final class PortsMacAddressIndexMigrationTest extends DBTestCase
{
    public function testMigrationAddsAndRemovesNonUniqueMacAddressIndex(): void
    {
        $previousConnection = DB::getDefaultConnection();
        config(['database.connections.ports_mac_migration' => array_replace(config('database.connections.testing'), [
            'prefix' => 'ports_mac_test_',
            'prefix_indexes' => false,
        ])]);
        DB::setDefaultConnection('ports_mac_migration');

        try {
            Schema::create('ports', function (Blueprint $table): void {
                $table->increments('port_id');
                $table->string('ifPhysAddress', 64)->nullable();
            });
            $migration = require base_path('database/migrations/2026_12_26_000000_add_ifphysaddress_index_to_ports_table.php');

            $migration->up();
            $this->assertTrue(Schema::hasIndex('ports', 'ports_ifphysaddress_index'));

            DB::table('ports')->insert([
                ['ifPhysAddress' => '001122334455'],
                ['ifPhysAddress' => '001122334455'],
            ]);
            $this->assertSame(2, DB::table('ports')->where('ifPhysAddress', '001122334455')->count());

            $migration->down();
            $this->assertFalse(Schema::hasIndex('ports', 'ports_ifphysaddress_index'));
            $this->assertSame(2, DB::table('ports')->count());
        } finally {
            Schema::dropIfExists('ports');
            DB::purge('ports_mac_migration');
            DB::setDefaultConnection($previousConnection);
        }
    }
}
