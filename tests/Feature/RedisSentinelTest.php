<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use LibreNMS\Tests\TestCase;

final class RedisSentinelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('REDIS_SENTINEL_HOSTS') || config('cache.default') !== 'redis') {
            $this->markTestSkipped('Needs the Sentinel settings from doc/Extensions/Redis-Sentinel.md');
        }
    }

    public function testCache(): void
    {
        Cache::put('sentinel-test', 'value', 60);

        $this->assertSame('value', Cache::get('sentinel-test'));
    }

    public function testLock(): void
    {
        $lock = Cache::lock('sentinel-test-lock', 60);

        $this->assertTrue($lock->get());
        $this->assertFalse(Cache::lock('sentinel-test-lock', 60)->get());
        $this->assertTrue($lock->release());
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function testSession(): void
    {
        $session = Session::driver('redis');
        $session->put('sentinel-test', 'value');
        $session->save();

        $id = $session->getId();
        $session->flush();
        $session->setId($id);
        $session->start();

        $this->assertSame('value', $session->get('sentinel-test'));
    }
}
