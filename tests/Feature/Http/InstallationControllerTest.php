<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\PermissionRegistrar;

final class InstallationControllerTest extends TestCase
{
    public function testDatabaseCacheUsesInstallerConnection(): void
    {
        config(['librenms.install' => true, 'cache.default' => 'database']);

        // resolve the cache store on the original connection, as happens while booting
        $registrar = app(PermissionRegistrar::class);
        $registrar->initializeCache();

        $this->withSession(['db' => ['host' => '127.0.0.1', 'port' => 1]])
            ->get(route('install.action.steps'))
            ->assertOk();

        foreach ([Cache::store()->getStore(), $registrar->getCacheStore()] as $store) {
            $this->assertInstanceOf(DatabaseStore::class, $store);
            $connection = $store->getConnection();
            $this->assertInstanceOf(Connection::class, $connection);
            $this->assertSame('setup', $connection->getName());
        }
    }

    public function testInstallerConnectionUsesUnixSocket(): void
    {
        config(['librenms.install' => true]);

        $this->withSession(['db' => ['host' => 'localhost', 'unix_socket' => '/nonexistent/mysql.sock']])
            ->get(route('install.action.steps'))
            ->assertOk();

        $this->assertSame('/nonexistent/mysql.sock', config('database.connections.setup.unix_socket'));
    }
}
