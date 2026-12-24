<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Queue;

use App\Facades\LibrenmsConfig;
use App\Models\Config;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use LibreNMS\Tests\TestCase;

final class WorkerSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        LibrenmsConfig::invalidateCache(); // the cached settings are shared with other tests

        parent::tearDown();
    }

    public function testRunningWorkerUsesChangedSettings(): void
    {
        event(new Looping('redis', 'poll'));
        $this->assertNotFalse(LibrenmsConfig::get('poller_modules.netstats'));
        $datastore = app('Datastore');

        // saved by another process, for example the web interface
        Config::create(['config_name' => 'poller_modules.netstats', 'config_value' => false]);
        LibrenmsConfig::invalidateCache();

        event(new Looping('redis', 'poll'));
        $this->assertNotFalse(LibrenmsConfig::get('poller_modules.netstats'), 'settings are not loaded for every job');
        $this->assertSame($datastore, app('Datastore'));

        $this->travel(61)->seconds();
        event(new Looping('redis', 'poll'));
        $this->assertFalse(LibrenmsConfig::get('poller_modules.netstats'));
        $this->assertNotSame($datastore, app('Datastore'));
    }
}
