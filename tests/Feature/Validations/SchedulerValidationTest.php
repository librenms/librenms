<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Validations;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Binaries;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Scheduler;
use LibreNMS\Validator;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class SchedulerValidationTest extends TestCase
{
    private string $tempSystemdDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempSystemdDir = sys_get_temp_dir() . '/librenms-systemd-test-' . uniqid('', true);
        mkdir($this->tempSystemdDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $timer = $this->tempSystemdDir . '/librenms-scheduler.timer';
        if (is_link($timer) || is_file($timer)) {
            unlink($timer);
        }
        if (is_dir($this->tempSystemdDir)) {
            rmdir($this->tempSystemdDir);
        }

        parent::tearDown();
    }

    public function testOkWhenSchedulerIsRunning(): void
    {
        Cache::put('scheduler_working', now()->timestamp, now()->addMinutes(6));
        Cache::forget('scheduler_legacy_timer');

        $validator = $this->makeValidator('/opt/librenms');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $this->assertSame(ValidationResult::SUCCESS, $validator->getGroupStatus('scheduler'));
        $this->assertSame([], $validator->getResults('scheduler'));
    }

    public function testNotRunningWithSystemdFreshInstall(): void
    {
        Cache::forget('scheduler_working');
        $this->mockSystemctl('/usr/bin/systemctl');

        $validator = $this->makeValidator('/opt/librenms');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $results = $validator->getResults('scheduler');
        $this->assertCount(1, $results);
        $this->assertSame(ValidationResult::FAILURE, $results[0]->getStatus());
        $this->assertSame('Scheduler is not running', $results[0]->getMessage());
        $this->assertSame([
            'sudo cp /opt/librenms/dist/librenms-scheduler.service /etc/systemd/system/',
            'sudo systemctl daemon-reload',
            'sudo systemctl enable --now librenms-scheduler.service',
        ], $results[0]->getFix());
    }

    public function testNotRunningWithSystemdCustomDirectory(): void
    {
        Cache::forget('scheduler_working');
        $this->mockSystemctl('/usr/bin/systemctl');

        $validator = $this->makeValidator('/srv/librenms/');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $results = $validator->getResults('scheduler');
        $this->assertCount(1, $results);
        $this->assertSame([
            "sudo sh -c 'sed \"s#/opt/librenms#/srv/librenms#\" /srv/librenms/dist/librenms-scheduler.service > /etc/systemd/system/librenms-scheduler.service'",
            'sudo systemctl daemon-reload',
            'sudo systemctl enable --now librenms-scheduler.service',
        ], $results[0]->getFix());
    }

    #[DataProvider('legacyTimerFiles')]
    public function testNotRunningWithSystemdRemovesExistingLegacyTimer(bool $danglingSymlink): void
    {
        Cache::forget('scheduler_working');
        $this->mockSystemctl('/usr/bin/systemctl');

        $timerPath = $this->tempSystemdDir . '/librenms-scheduler.timer';
        if ($danglingSymlink) {
            symlink('/opt/librenms/dist/does-not-exist.timer', $timerPath);
        } else {
            file_put_contents($timerPath, "[Timer]\nOnCalendar=minutely\n");
        }

        $validator = $this->makeValidator('/opt/librenms');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $results = $validator->getResults('scheduler');
        $this->assertCount(1, $results);
        $this->assertSame(ValidationResult::FAILURE, $results[0]->getStatus());
        $this->assertSame([
            'sudo systemctl disable --now librenms-scheduler.timer || true',
            'sudo rm -f /etc/systemd/system/librenms-scheduler.timer',
            'sudo cp /opt/librenms/dist/librenms-scheduler.service /etc/systemd/system/',
            'sudo systemctl daemon-reload',
            'sudo systemctl enable librenms-scheduler.service',
            'sudo systemctl restart librenms-scheduler.service',
        ], $results[0]->getFix());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function legacyTimerFiles(): array
    {
        return [
            'copied timer unit file' => [false],
            'dangling symlinked timer unit' => [true],
        ];
    }

    public function testNotRunningWithoutSystemdFallsBackToCron(): void
    {
        Cache::forget('scheduler_working');
        $this->mockSystemctl(null);

        $validator = $this->makeValidator('/opt/librenms');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $results = $validator->getResults('scheduler');
        $this->assertCount(1, $results);
        $this->assertSame(ValidationResult::FAILURE, $results[0]->getStatus());
        $this->assertSame([
            'sudo cp /opt/librenms/dist/librenms-scheduler.cron /etc/cron.d/',
        ], $results[0]->getFix());
    }

    public function testLegacyTimerWarnsWithSystemdMigrationCommandsEvenWithoutLocalSystemctl(): void
    {
        Cache::put('scheduler_working', now()->timestamp, now()->addMinutes(6));
        Cache::put('scheduler_legacy_timer', true, now()->addMinutes(6));
        $this->mock(Binaries::class, fn (MockInterface $mock) => $mock->shouldNotReceive('find'));

        $validator = $this->makeValidator('/opt/librenms');
        (new Scheduler($this->tempSystemdDir))->validate($validator);

        $results = $validator->getResults('scheduler');
        $this->assertCount(1, $results);
        $this->assertSame(ValidationResult::WARNING, $results[0]->getStatus());
        $this->assertStringContainsString('librenms-scheduler.timer', $results[0]->getMessage());
        $this->assertSame([
            'sudo systemctl disable --now librenms-scheduler.timer || true',
            'sudo rm -f /etc/systemd/system/librenms-scheduler.timer',
            'sudo cp /opt/librenms/dist/librenms-scheduler.service /etc/systemd/system/',
            'sudo systemctl daemon-reload',
            'sudo systemctl enable librenms-scheduler.service',
            'sudo systemctl restart librenms-scheduler.service',
        ], $results[0]->getFix());
    }

    /**
     * @param  array<string, string|null>  $env
     */
    #[DataProvider('schedulerEnvironments')]
    public function testOperationalCheckDetectsLegacySystemdTimer(array $env, bool $expectedLegacy): void
    {
        Cache::put('scheduler_legacy_timer', true, now()->addMinutes(6));
        Cache::forget('scheduler_working');

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event): bool => $event instanceof CallbackEvent && $event->description === 'schedule operational check');

        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertSame('* * * * *', $event->expression);

        $previous = [];
        foreach (['INVOCATION_ID', 'JOURNAL_STREAM', 'LIBRENMS_SCHEDULER'] as $key) {
            $previous[$key] = getenv($key);
            if (($env[$key] ?? null) === null) {
                putenv($key);
            } else {
                putenv("$key={$env[$key]}");
            }
        }

        try {
            $event->run($this->app);
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === false) {
                    putenv($key);
                } else {
                    putenv("$key=$value");
                }
            }
        }

        $this->assertTrue(Cache::has('scheduler_working'));
        $this->assertSame($expectedLegacy, (bool) Cache::get('scheduler_legacy_timer'));
    }

    /**
     * @return array<string, array{array<string, string|null>, bool}>
     */
    public static function schedulerEnvironments(): array
    {
        return [
            'old systemd oneshot timer' => [
                ['INVOCATION_ID' => 'abc123', 'JOURNAL_STREAM' => null, 'LIBRENMS_SCHEDULER' => null],
                true,
            ],
            'new systemd service' => [
                ['INVOCATION_ID' => 'abc123', 'JOURNAL_STREAM' => '8:12345', 'LIBRENMS_SCHEDULER' => 'service'],
                false,
            ],
            'new systemd service without journal' => [
                ['INVOCATION_ID' => 'abc123', 'JOURNAL_STREAM' => null, 'LIBRENMS_SCHEDULER' => 'service'],
                false,
            ],
            'systemd-cron transient unit' => [
                ['INVOCATION_ID' => 'abc123', 'JOURNAL_STREAM' => '8:12345', 'LIBRENMS_SCHEDULER' => null],
                false,
            ],
            'plain cron or container' => [
                ['INVOCATION_ID' => null, 'JOURNAL_STREAM' => null, 'LIBRENMS_SCHEDULER' => null],
                false,
            ],
        ];
    }

    private function mockSystemctl(?string $path): void
    {
        $this->mock(Binaries::class, function (MockInterface $mock) use ($path): void {
            $mock->shouldReceive('find')->with('systemctl')->andReturn($path);
        });
    }

    private function makeValidator(string $baseDir): Validator
    {
        return new class($baseDir) extends Validator
        {
            public function __construct(private readonly string $baseDir)
            {
            }

            public function getBaseDir(): string
            {
                return $this->baseDir;
            }
        };
    }
}
