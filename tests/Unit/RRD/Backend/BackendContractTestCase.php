<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\RRD\Backend;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\File;
use LibreNMS\Data\Store\Rrd;
use LibreNMS\Exceptions\RrdCachedConnectionException;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdGraphException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Binaries;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The same scenarios run against every backend with local files and through rrdcached
 * over a unix socket and over tcp, to keep their behavior consistent
 */
abstract class BackendContractTestCase extends TestCase
{
    protected string $directory;
    final protected RrdBackendInterface $backend;
    private ?Process $daemon = null;

    abstract protected function makeBackend(?string $rrdcached): RrdBackendInterface;

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return [
            'local files' => ['local'],
            'rrdcached unix socket' => ['unix'],
            'rrdcached tcp' => ['tcp'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/librenms-rrd-' . uniqid();
        File::ensureDirectoryExists("$this->directory/rrd/host1");
        LibrenmsConfig::set('rrd_dir', "$this->directory/rrd");
        LibrenmsConfig::set('rrd.heartbeat', 600);
    }

    protected function tearDown(): void
    {
        unset($this->backend); // backends release their process or socket when destroyed
        $this->daemon?->stop(0); // skip the clean shutdown, which waits a second for rrdcached to flush
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    /**
     * Start the backend, with a private rrdcached daemon unless using local files
     */
    protected function start(string $mode): void
    {
        $rrdcached = match ($mode) {
            'unix' => 'unix:' . $this->directory . '/s',
            'tcp' => '127.0.0.1:' . $this->freePort(),
            default => null,
        };

        if ($rrdcached) {
            $this->startDaemon($rrdcached);
        }

        LibrenmsConfig::set('rrdcached', $rrdcached ?? '');
        $this->backend = $this->makeBackend($rrdcached);
    }

    #[DataProvider('modes')]
    public function testCreateAndExists(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');

        $this->create($rrd);

        $this->assertFileExists($rrd->fullPath());
    }

    public function testProbesRemoteFilesWithoutLocalRrdDirectory(): void
    {
        $this->start('tcp');
        $this->create(RrdPath::make('host1', 'test.rrd'));
        LibrenmsConfig::set('rrd_dir', "$this->directory/no-local-rrd");
        $this->app->instance(RrdBackendInterface::class, $this->makeBackend(LibrenmsConfig::get('rrdcached')));
        $store = new Rrd;

        $this->assertTrue($store->checkRrdExists(RrdPath::make('host1', 'test.rrd')));
        $this->assertFalse($store->checkRrdExists(RrdPath::make('host1', 'missing.rrd')));
    }

    public function testUnreachableDaemonDoesNotReportFileMissing(): void
    {
        $this->start('tcp');
        $this->daemon->stop(0);
        LibrenmsConfig::set('rrd_dir', "$this->directory/no-local-rrd");
        $this->app->instance(RrdBackendInterface::class, $this->backend);

        $this->expectException(RrdCachedConnectionException::class);

        (new Rrd)->checkRrdExists(RrdPath::make('host1', 'test.rrd'));
    }

    #[DataProvider('modes')]
    public function testCreateFromSource(string $mode): void
    {
        // write the source directly, so it is on disk and not queued in rrdcached
        $source = RrdPath::make('host1', 'source.rrd');
        $timestamp = time() + 300;
        $this->rrdtool('create', $source->fullPath(), '--step', '300', 'DS:a:GAUGE:600:U:U', 'RRA:AVERAGE:0.5:1:10');
        $this->rrdtool('update', $source->fullPath(), "$timestamp:42");
        $this->start($mode);

        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->backend->create($rrd, RrdDefinition::make()
            ->addDataset('copied', 'GAUGE', source_ds: 'a', source_file: $source)
            ->setStep(300)
            ->setRras(['RRA:AVERAGE:0.5:1:10']));

        // the test daemon shares storage, so sources are used in every mode
        $this->assertSame((string) $timestamp, $this->info($rrd)['last_update'] ?? null);
    }

    #[DataProvider('modes')]
    public function testCreateWithMissingSource(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->backend->create($rrd, RrdDefinition::make()
            ->addDataset('copied', 'GAUGE', source_ds: 'a', source_file: RrdPath::make('host1', 'missing.rrd'))
            ->setStep(300)
            ->setRras(['RRA:AVERAGE:0.5:1:10']));

        $this->assertArrayHasKey('ds[copied].type', $this->info($rrd));
    }

    #[DataProvider('modes')]
    public function testCreateExistingFileIsLeftAlone(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);
        $this->create($rrd);

        $this->assertFileExists($rrd->fullPath());
    }

    #[DataProvider('modes')]
    public function testUpdate(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);

        $this->backend->update($rrd, [5, null]);
        $this->backend->update($rrd, [6, 1], time() + 300);

        $this->assertFileExists($rrd->fullPath());
    }

    #[DataProvider('modes')]
    public function testUpdateMissingFile(string $mode): void
    {
        $this->start($mode);
        $this->expectException(RrdNotFoundException::class);
        $this->backend->update(RrdPath::make('host1', 'missing.rrd'), [5, 6]);
    }

    #[DataProvider('modes')]
    public function testTune(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);

        $this->backend->tune($rrd, ['a' => ['max' => 100], 'b' => ['min' => 1, 'max' => 200]]);

        $info = $this->info($rrd);
        $this->assertSame('1.0000000000e+02', $info['ds[a].max']);
        $this->assertSame('1.0000000000e+00', $info['ds[b].min']);
        $this->assertSame('2.0000000000e+02', $info['ds[b].max']);

        $this->backend->tune($rrd, ['a' => ['max' => null]]);
        $this->assertSame('NaN', $this->info($rrd)['ds[a].max']);
    }

    #[DataProvider('modes')]
    public function testTuneMissingFile(string $mode): void
    {
        $this->start($mode);
        $this->expectException(RrdNotFoundException::class);
        $this->backend->tune(RrdPath::make('host1', 'missing.rrd'), ['a' => ['max' => 100]]);
    }

    #[DataProvider('modes')]
    public function testRenameDataSources(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);

        $this->backend->renameDataSources($rrd, ['a' => 'c', 'b' => 'd']);

        $info = $this->info($rrd);
        $this->assertSame('"GAUGE"', $info['ds[c].type']);
        $this->assertSame('"COUNTER"', $info['ds[d].type']);
        $this->assertArrayNotHasKey('ds[a].type', $info);

        // a new name can be the old name of another data source
        $this->backend->renameDataSources($rrd, ['c' => 'd', 'd' => 'e']);

        $info = $this->info($rrd);
        $this->assertSame('"GAUGE"', $info['ds[d].type']);
        $this->assertSame('"COUNTER"', $info['ds[e].type']);

        // the temporary names avoid the data sources that keep their name
        $this->backend->renameDataSources($rrd, ['d' => 'lnms_rename_1', 'e' => 'e']);
        $this->backend->renameDataSources($rrd, ['lnms_rename_1' => 'lnms_rename_1', 'e' => 'f']);

        $info = $this->info($rrd);
        $this->assertSame('"GAUGE"', $info['ds[lnms_rename_1].type']);
        $this->assertSame('"COUNTER"', $info['ds[f].type']);
    }

    #[DataProvider('modes')]
    public function testRenameUnknownDataSource(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);

        try {
            $this->backend->renameDataSources($rrd, ['c' => 'c']);
            $this->fail('renaming a data source the file does not have must fail');
        } catch (RrdException $e) {
            $this->assertNotInstanceOf(RrdNotFoundException::class, $e);
        }
        $this->assertSame('"GAUGE"', $this->info($rrd)['ds[a].type']);
    }

    #[DataProvider('modes')]
    public function testRenameDataSourcesMissingFile(string $mode): void
    {
        $this->start($mode);
        $this->expectException(RrdNotFoundException::class);
        $this->backend->renameDataSources(RrdPath::make('host1', 'missing.rrd'), ['a' => 'c']);
    }

    #[DataProvider('modes')]
    public function testList(string $mode): void
    {
        $this->start($mode);
        foreach (['port-id2.rrd', 'port-id1.rrd', 'sensor-temp.rrd'] as $file) {
            $this->create(RrdPath::make('host1', $file));
        }

        $files = array_map(fn (RrdPath $path): string => $path->relativePath(), $this->backend->list('host1', 'port'));
        sort($files);

        $this->assertSame(['host1/port-id1.rrd', 'host1/port-id2.rrd'], $files);
        $this->assertCount(3, $this->backend->list('host1'));
    }

    #[DataProvider('modes')]
    public function testListMissingHost(string $mode): void
    {
        $this->start($mode);
        $this->assertSame([], $this->backend->list('missing-host'));
    }

    #[DataProvider('modes')]
    public function testGraph(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $this->create($rrd);

        $image = $this->backend->graph(['--start', '-1h', "DEF:a=$rrd:a:AVERAGE", 'LINE1:a#ff0000'], 'Pacific/Auckland');

        $this->assertStringStartsWith("\x89PNG", $image);
    }

    #[DataProvider('modes')]
    public function testGraphError(string $mode): void
    {
        $this->start($mode);
        $this->expectException(RrdGraphException::class);
        $this->backend->graph(['--start', '-1h', 'DEF:a=' . RrdPath::make('host1', 'missing.rrd') . ':a:AVERAGE', 'LINE1:a#ff0000']);
    }

    #[DataProvider('modes')]
    public function testXport(string $mode): void
    {
        $this->start($mode);
        $rrd = RrdPath::make('host1', 'test.rrd');
        $start = intdiv(time(), 300) * 300;
        $this->rrdtool('create', $rrd->fullPath(), '--start', (string) $start, ...$this->definition()->getCreateArguments());
        foreach ([1, 2, 3] as $row) {
            $this->backend->update($rrd, [$row * 10, null], $start + $row * 300);
        }

        $export = $this->backend->xport(['--start', (string) $start, '--end', (string) ($start + 900), '--maxrows', '10', "DEF:a=$rrd:a:AVERAGE", "DEF:b=$rrd:b:AVERAGE", 'XPORT:a:first', 'XPORT:b:second']);

        $this->assertSame(['first', 'second'], array_keys($export));
        $this->assertSame(array_keys($export['first']), array_keys($export['second']));
        // rows are at the end of their interval
        $this->assertSame([$start + 300 => 10.0, $start + 600 => 20.0, $start + 900 => 30.0], array_filter($export['first'], fn (?float $value): bool => $value !== null));
        $this->assertContains(null, $export['second'], 'unknown values are null');
    }

    #[DataProvider('modes')]
    public function testXportError(string $mode): void
    {
        $this->start($mode);
        $this->expectException(RrdException::class);
        $this->backend->xport(['--start', '-1h', 'DEF:a=' . RrdPath::make('host1', 'missing.rrd') . ':a:AVERAGE', 'XPORT:a:a']);
    }

    protected function create(RrdPath $rrd): void
    {
        $this->backend->create($rrd, $this->definition());
    }

    private function definition(): RrdDefinition
    {
        return RrdDefinition::make()
            ->addDataset('a', 'GAUGE')
            ->addDataset('b', 'COUNTER')
            ->setStep(300)
            ->setRras(['RRA:AVERAGE:0.5:1:10']);
    }

    /**
     * @return array<string, string>
     */
    private function info(RrdPath $rrd): array
    {
        $info = [];
        foreach (explode("\n", trim($this->rrdtool('info', $rrd->fullPath()))) as $line) {
            [$key, $value] = explode(' = ', $line, 2);
            $info[$key] = $value;
        }

        return $info;
    }

    /**
     * Run rrdtool directly on the files, without rrdcached
     */
    private function rrdtool(string ...$arguments): string
    {
        // found the same way as the backend's RrdProcess
        $rrdtool = app(Binaries::class)->find('rrdtool');
        if ($rrdtool === null) {
            $this->markTestSkipped('rrdtool is needed to inspect rrd files');
        }

        $process = new Process([$rrdtool, ...$arguments]);
        $process->mustRun();

        return $process->getOutput();
    }

    private function startDaemon(string $address): void
    {
        $binary = (new ExecutableFinder)->find('rrdcached');
        if ($binary === null) {
            $this->markTestSkipped('rrdcached is not installed');
        }

        // -g foreground, -B restrict to the base dir, -R allow creating directories
        $this->daemon = new Process([$binary, '-g', '-l', $address, '-b', "$this->directory/rrd", '-B', '-R', '-p', "$this->directory/rrdcached.pid"]);
        $this->daemon->start();

        $stream = str_starts_with($address, 'unix:') ? 'unix://' . substr($address, 5) : "tcp://$address";
        for ($i = 0; $i < 50; $i++) {
            $socket = @stream_socket_client($stream);
            if ($socket) {
                fclose($socket);

                return;
            }
            usleep(100000);
        }

        $this->fail('rrdcached did not start: ' . $this->daemon->getErrorOutput());
    }

    protected function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        return $port;
    }
}
