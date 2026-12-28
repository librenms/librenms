<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\RRD;

use App\Facades\LibrenmsConfig;
use LibreNMS\Exceptions\RrdCachedConnectionException;
use LibreNMS\Exceptions\RrdCorruptionException;
use LibreNMS\Exceptions\RrdDsMismatchException;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdExecutableNotFoundException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\Exceptions\RrdPermissionException;
use LibreNMS\Exceptions\RrdUnknownException;
use LibreNMS\Exceptions\RrdUpdateTooFrequentException;
use LibreNMS\RRD\RrdProcess;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Binaries;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

final class RrdProcessTest extends TestCase
{
    private MockInterface&LoggerInterface $logger;
    private MockInterface&Process $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = Mockery::mock(LoggerInterface::class);
        $this->logger->shouldReceive('debug')->byDefault();

        $this->process = Mockery::mock(Process::class);
        $this->process->shouldReceive('setInput')->byDefault();
        $this->process->shouldReceive('setTimeout')->byDefault();
        $this->process->shouldReceive('setIdleTimeout')->byDefault();
        $this->process->shouldReceive('start')->byDefault();
        $this->process->shouldReceive('isRunning')->andReturn(false, true)->byDefault();
        $this->process->shouldReceive('clearOutput')->byDefault();
        $this->process->shouldReceive('stop')->byDefault();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testRunCommandSuccessfully(): void
    {
        $this->process->shouldReceive('getOutput')->andReturn("some output\nOK u:0.01 s:0.02 r:0.03\n");
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "OK u:0.01 s:0.02 r:0.03\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $output = $rrdProcess->run('info test.rrd');

        $this->assertSame('some output', $output);
    }

    public function testRestartsProcessThatSatIdle(): void
    {
        $this->process->shouldReceive('getOutput')->andReturn("OK u:0.01 s:0.02 r:0.03\n");
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "OK u:0.01 s:0.02 r:0.03\n"));
        $this->process->shouldReceive('isRunning')->andReturn(true);

        $started = 0;
        $rrdProcess = new RrdProcess($this->logger, new Binaries, 0, function () use (&$started): MockInterface&Process {
            $started++;

            return $this->process;
        });
        $rrdProcess->run('info test.rrd');
        $rrdProcess->run('info test.rrd');

        $this->assertSame(2, $started);
    }

    public function testThrowsNotFoundExceptionWhenFileIsMissing(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: No such file test.rrd\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('No such file test.rrd');

        $rrdProcess->run('info test.rrd');
    }

    public function testThrowsUpdateTooFrequentException(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: illegal attempt to update using time 123456789\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdUpdateTooFrequentException::class);
        $this->expectExceptionMessageIsOrContains('illegal attempt to update using time 123456789');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsCachedConnectionException(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: Unable to connect to rrdcached\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdCachedConnectionException::class);
        $this->expectExceptionMessageIsOrContains('Unable to connect to rrdcached');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsCachedConnectionExceptionWhenSocketMissing(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: Unable to connect to rrdcached: No such file or directory.\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdCachedConnectionException::class);
        $this->expectExceptionMessageIsOrContains('Unable to connect to rrdcached: No such file or directory.');

        $rrdProcess->run('update test.rrd N:1');
    }

    /** @return array<string, array{string}> */
    public static function rrdcachedTransportErrors(): array
    {
        return [
            'socket error' => ['ERROR: request: socket error (32) while talking to rrdcached'],
            'internal error' => ['ERROR: request: internal error while talking to rrdcached'],
        ];
    }

    #[DataProvider('rrdcachedTransportErrors')]
    public function testRrdcachedTransportErrorsAreConnectionErrors(string $error): void
    {
        $this->assertInstanceOf(RrdCachedConnectionException::class, RrdException::parse($error));
    }

    public function testRestartsInRrdDirOnceItExists(): void
    {
        $rrdDir = sys_get_temp_dir() . '/librenms-rrd-process-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrdDir);
        LibrenmsConfig::set('rrdcached', '');
        $binaries = Mockery::mock(Binaries::class);
        $binaries->shouldReceive('path')->with('rrdtool')->andReturn('/bin/sh'); // sh - runs commands from stdin like rrdtool -
        $rrdProcess = new RrdProcess($this->logger, $binaries, 300, allowMissingRrdDir: true);
        $pwd = 'pwd; echo "OK u:0"';

        try {
            $this->assertSame('/', $rrdProcess->run($pwd), 'without rrd_dir, run from /');
            $this->assertSame('/', $rrdProcess->run($pwd), 'keep the process while rrd_dir is missing');

            mkdir($rrdDir);
            $this->assertSame(realpath($rrdDir), $rrdProcess->run($pwd));
        } finally {
            $rrdProcess->stop();
            @rmdir($rrdDir);
        }
    }

    public function testThrowsGenericRrdException(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: something went wrong\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdException::class);
        $this->expectExceptionMessageIsOrContains('something went wrong');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsExceptionOnDatasourceCountMismatch(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: test.rrd: expected 2 data source readings (got 1) from N\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdDsMismatchException::class);
        $this->expectExceptionMessageIsOrContains('expected 2 data source readings (got 1) from N');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsExceptionOnUnknownDatasourceName(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: unknown DS name 'nonexistent'\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdDsMismatchException::class);
        $this->expectExceptionMessageIsOrContains("unknown DS name 'nonexistent'");

        $rrdProcess->run('update test.rrd -t nonexistent N:1');
    }

    public function testThrowsExceptionOnExtraDataInUpdateArgument(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: test.rrd: found extra data on update argument: 2:3\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdDsMismatchException::class);
        $this->expectExceptionMessageIsOrContains('found extra data on update argument: 2:3');

        $rrdProcess->run('update test.rrd N:1:2:3');
    }

    public function testThrowsExceptionOnExpectedTimestampNotFoundInDataSource(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(
            Process::OUT,
            "ERROR: test.rrd: expected timestamp not found in data source from foo=2\n"
        ));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdDsMismatchException::class);
        $this->expectExceptionMessageIsOrContains(
            'expected timestamp not found in data source from foo=2'
        );

        $rrdProcess->run('update test.rrd foo=2');
    }

    public function testThrowsExceptionOnPermissionDenied(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: opening 'test.rrd': Permission denied\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdPermissionException::class);
        $this->expectExceptionMessageIsOrContains("opening 'test.rrd': Permission denied");

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsExceptionOnCannotCreateTemporaryFile(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: Cannot create temporary file\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdPermissionException::class);
        $this->expectExceptionMessageIsOrContains('Cannot create temporary file');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testThrowsExceptionOnCorruptRrdFile(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: reached EOF while loading header rrd->stat_head\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdCorruptionException::class);
        $this->expectExceptionMessageIsOrContains('reached EOF while loading header rrd->stat_head');

        $rrdProcess->run('info test.rrd');
    }

    public function testThrowsExceptionOnErrorOutputOnStderr(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::ERR, "ERROR: some error occurred\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdException::class);
        $this->expectExceptionMessageIsOrContains('some error occurred');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testLogsWarningOnGenericStderrOutput(): void
    {
        $this->logger->shouldReceive('warning')->with('RRDtool stderr: Fontconfig warning: something')->once();

        $this->process->shouldReceive('waitUntil')->andReturnUsing(function ($callback) {
            $this->assertFalse($callback(Process::ERR, "Fontconfig warning: something\n"));

            return $callback(Process::OUT, "OK u:0.01 s:0.02 r:0.03\n");
        });
        $this->process->shouldReceive('getOutput')->andReturn("OK u:0.01 s:0.02 r:0.03\n");

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $output = $rrdProcess->run('update test.rrd N:1');

        $this->assertSame('', $output);
    }

    public function testIgnoresEmptyStderrOutput(): void
    {
        $this->logger->shouldNotReceive('warning');

        $this->process->shouldReceive('waitUntil')->andReturnUsing(function ($callback) {
            $this->assertFalse($callback(Process::ERR, "  \n  "));

            return $callback(Process::OUT, "OK u:0.01 s:0.02 r:0.03\n");
        });
        $this->process->shouldReceive('getOutput')->andReturn("OK u:0.01 s:0.02 r:0.03\n");

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $output = $rrdProcess->run('update test.rrd N:1');

        $this->assertSame('', $output);
    }

    public function testThrowsExceptionWhenRrdtoolNotFound(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::ERR, "sh: line 1: exec: rrdtool: not found\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdExecutableNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('sh: line 1: exec: rrdtool: not found');

        $rrdProcess->run('info test.rrd');
    }

    public function testThrowsUnknownExceptionForUnclassifiedErrors(): void
    {
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "ERROR: something completely unexpected\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);

        $this->expectException(RrdUnknownException::class);
        $this->expectExceptionMessageIsOrContains('something completely unexpected');

        $rrdProcess->run('update test.rrd N:1');
    }

    public function testCanWaitForCustomString(): void
    {
        $this->process->shouldReceive('getOutput')->andReturn("some output\nDONE\n");
        $this->process->shouldReceive('waitUntil')->andReturnUsing(fn ($callback) => $callback(Process::OUT, "DONE\n"));

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $output = $rrdProcess->run('info test.rrd', 'DONE');

        $this->assertSame("some output\nDONE", $output);
    }

    public function testStartProcessOnlyIfNotRunning(): void
    {
        $process = Mockery::mock(Process::class);
        $process->shouldReceive('setInput');
        $process->shouldReceive('setTimeout');
        $process->shouldReceive('setIdleTimeout');
        $process->shouldReceive('start')->once();
        $process->shouldReceive('isRunning')->andReturn(true);
        $process->shouldReceive('stop');

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn () => $process);
        $rrdProcess->start(); // null -> start
        $rrdProcess->start(); // isRunning(true) -> don't start

        $this->expectNotToPerformAssertions();
    }

    public function testStopProcess(): void
    {
        $this->process->shouldReceive('stop')->once();

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $rrdProcess->start();
        $rrdProcess->stop();

        $this->expectNotToPerformAssertions();
    }

    public function testDestructorStopsProcess(): void
    {
        $this->process->shouldReceive('stop')->once();

        $rrdProcess = new RrdProcess($this->logger, new Binaries, 300, fn (): MockInterface&\Symfony\Component\Process\Process => $this->process);
        $rrdProcess->start();

        unset($rrdProcess);
        $this->expectNotToPerformAssertions();
    }
}
