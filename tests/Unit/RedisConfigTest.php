<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use Illuminate\Redis\RedisManager;
use LibreNMS\Tests\TestCase;
use Predis\Connection\Replication\SentinelReplication;

final class RedisConfigTest extends TestCase
{
    public function testRedisSentinelUsesSentinelReplicationWhenClusterUnset(): void
    {
        $config = $this->loadDatabaseConfig([
            'REDIS_CLUSTER' => null,
            'REDIS_SENTINEL_HOSTS' => 'redis://sentinel1:26379,redis://sentinel2:26379',
            'REDIS_SENTINEL_SERVICE' => 'mymaster',
        ]);

        $this->assertArrayNotHasKey('cluster', $config['redis']['options']);

        $manager = new RedisManager($this->app, 'predis', $config['redis']);
        $sessionConnection = $manager->resolve('sentinel_session');
        $cacheConnection = $manager->resolve('sentinel_cache');

        $this->assertInstanceOf(SentinelReplication::class, $sessionConnection->client()->getConnection());
        $this->assertInstanceOf(SentinelReplication::class, $cacheConnection->client()->getConnection());
    }

    public function testRedisClusterFalseOrEmptyOmitsClusterOption(): void
    {
        foreach (['false', ''] as $value) {
            $config = $this->loadDatabaseConfig([
                'REDIS_CLUSTER' => $value,
                'REDIS_SENTINEL_HOSTS' => 'redis://sentinel1:26379',
                'REDIS_SENTINEL_SERVICE' => 'mymaster',
            ]);

            $this->assertArrayNotHasKey('cluster', $config['redis']['options']);

            $manager = new RedisManager($this->app, 'predis', $config['redis']);
            $connection = $manager->resolve('sentinel_session');

            $this->assertInstanceOf(SentinelReplication::class, $connection->client()->getConnection());
        }
    }

    public function testRedisClusterOptionIncludedWhenExplicitlySet(): void
    {
        $config = $this->loadDatabaseConfig([
            'REDIS_CLUSTER' => 'redis',
        ]);

        $this->assertSame('redis', $config['redis']['options']['cluster']);
    }

    /**
     * @param  array<string, ?string>  $env
     * @return array<string, mixed>
     */
    private function loadDatabaseConfig(array $env): array
    {
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = [
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : false,
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : false,
                'getenv' => getenv($key),
            ];

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            return require base_path('config/database.php');
        } finally {
            foreach ($previous as $key => $orig) {
                if ($orig['env'] === false) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $orig['env'];
                }

                if ($orig['server'] === false) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $orig['server'];
                }

                if ($orig['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$orig['getenv']}");
                }
            }
        }
    }
}
