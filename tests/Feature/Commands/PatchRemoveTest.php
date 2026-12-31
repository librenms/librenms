<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Commands;

use App\Models\Notification;
use App\Patches\Patch;
use App\Patches\PatchManager;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Util\Notifications;
use Mockery\MockInterface;

final class PatchRemoveTest extends InMemoryDbTestCase
{
    public function testBlockedNotificationIsRemovedWithTheLastPatch(): void
    {
        $title = trans('commands.patch:pre-update.blocked_title');
        Notifications::create($title, 'blocked', 'test', 2);
        Notifications::create('Other notification', 'unrelated', 'test');
        $this->mockPatches(1, 2);

        // daily.sh updates the notification while there are patches left
        $this->artisan('patch:remove', ['pull-request' => ['1']])->assertExitCode(0);
        $this->assertTrue(Notification::where('title', $title)->exists());

        $this->artisan('patch:remove', ['pull-request' => ['2']])->assertExitCode(0);
        $this->assertFalse(Notification::where('title', $title)->exists());
        $this->assertTrue(Notification::where('title', 'Other notification')->exists());
    }

    private function mockPatches(int ...$prs): void
    {
        $patches = [];
        foreach ($prs as $pr) {
            $patches[$pr] = new Patch($pr, '', '', [], "Test PR $pr");
        }

        $this->mock(PatchManager::class, function (MockInterface $mock) use (&$patches): void {
            $mock->shouldReceive('all')->andReturnUsing(function () use (&$patches): array {
                return $patches;
            });
            $mock->shouldReceive('get')->andReturnUsing(function (int $pr) use (&$patches): ?Patch {
                return $patches[$pr] ?? null;
            });
            $mock->shouldReceive('remove')->andReturnUsing(function (Patch $patch) use (&$patches): array {
                unset($patches[$patch->pr]);

                return [];
            });
        });
    }
}
