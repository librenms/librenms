<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\RRD;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use LibreNMS\Data\Store\Rrd as RrdStore;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\HostRenameException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\RRD\RrdLocalFilesystem;
use LibreNMS\RRD\RrdPath;
use LibreNMS\RRD\RrdProcess;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class RrdNameTest extends TestCase
{
    public function testPath(): void
    {
        $testpath = Rrd::name('pswcs07.wcs.network', ['storage', 'hrstorage', 'C:\ Label: Serial Number 7e9e7a18']);
        $this->assertSame('pswcs07.wcs.network/storage-hrstorage-C___Label__Serial_Number_7e9e7a18.rrd', (string) $testpath);
        $this->assertSame((string) $testpath, $testpath->relativePath());
        $this->assertSame(rtrim(LibrenmsConfig::get('rrd_dir'), '/') . '/pswcs07.wcs.network/storage-hrstorage-C___Label__Serial_Number_7e9e7a18.rrd', $testpath->fullPath());
    }

    public function testFilesystemPathsAndPrefixPurge(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', '');
        LibrenmsConfig::set('rrd.enable', true);

        try {
            $device = new Device(['hostname' => 'example']);
            RrdLocalFilesystem::checkDirExists(RrdPath::make($device->hostname));
            $path = Rrd::name('example', ['port', 1]);
            $this->assertSame('example/port-1.rrd', $path->relativePath());
            touch($path->fullPath());
            touch("$rrd_dir/example/port-1-errors.rrd");
            touch("$rrd_dir/example/port-2.rrd");

            $this->assertTrue(Rrd::checkRrdExists($path));
            $this->assertSame(['example/port-1-errors.rrd', 'example/port-1.rrd'], Rrd::getRrdFiles('example', 'port-1'));
            RrdLocalFilesystem::purgeFiles('example', 'port-1');
            $this->assertFileDoesNotExist($path->fullPath());
            $this->assertFileDoesNotExist("$rrd_dir/example/port-1-errors.rrd");
            $this->assertFileExists("$rrd_dir/example/port-2.rrd");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemListsFilesUsingSanitizedPrefix(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir("$rrd_dir/example", 0775, true);
            touch("$rrd_dir/example/.._file.rrd");
            touch("$rrd_dir/example/port-1_extra.rrd");

            $files = RrdLocalFilesystem::getRrdFiles('example', '../file');
            $this->assertSame(['example/.._file.rrd'], array_map(fn (RrdPath $path): string => $path->relativePath(), $files));

            $files = RrdLocalFilesystem::getRrdFiles('example', ['port', '1/extra']);
            $this->assertSame(['example/port-1_extra.rrd'], array_map(fn (RrdPath $path): string => $path->relativePath(), $files));
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemAllowsDotPrefixWithoutPurgingOtherFiles(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir("$rrd_dir/example", 0775, true);
            touch("$rrd_dir/example/.hidden.rrd");
            touch("$rrd_dir/example/port-1.rrd");

            $files = RrdLocalFilesystem::getRrdFiles('example', '.');
            $this->assertSame(['example/.hidden.rrd'], array_map(fn (RrdPath $path): string => $path->relativePath(), $files));

            RrdLocalFilesystem::purgeFiles('example', '.');
            $this->assertFileDoesNotExist("$rrd_dir/example/.hidden.rrd");
            $this->assertFileExists("$rrd_dir/example/port-1.rrd");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemAllowsCurrentDirectoryPrefix(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir("$rrd_dir/example", 0775, true);
            touch("$rrd_dir/example/._file.rrd");
            touch("$rrd_dir/example/port-1.rrd");

            RrdLocalFilesystem::purgeFiles('example', './file');
            $this->assertFileDoesNotExist("$rrd_dir/example/._file.rrd");
            $this->assertFileExists("$rrd_dir/example/port-1.rrd");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testRemoteBackendListsAndChecksFilesWhileRecordingStatistics(): void
    {
        $path = RrdPath::make('remotehost', 'port-1.rrd');
        $backend = Mockery::mock(RrdBackendInterface::class);
        $backend->shouldReceive('remote')->twice()->andReturn(true);
        $backend->shouldReceive('last')->once()->with($path)->andReturn(123);
        $backend->shouldReceive('list')->once()->with('remotehost', 'port')->andReturn([$path]);
        $this->app->instance(RrdBackendInterface::class, $backend);
        $store = $this->app->make(RrdStore::class);

        $this->assertTrue($store->checkRrdExists($path));
        $this->assertSame(['remotehost/port-1.rrd'], $store->getRrdFiles('remotehost', 'port'));
        $this->assertSame(2, $store->getStats()->getTotalCount());
    }

    public function testFilesystemRenameWithoutExistingDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        RrdLocalFilesystem::renameDevice($this->renamedDevice('oldhost', 'newhost'));
        $this->assertDirectoryDoesNotExist($rrd_dir);
    }

    public function testFilesystemRenamesAndPurgesDeviceDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir("$rrd_dir/oldhost", 0775, true);
            touch("$rrd_dir/oldhost/port-1.rrd");

            RrdLocalFilesystem::renameDevice($this->renamedDevice('oldhost', 'newhost'));
            $this->assertFileExists("$rrd_dir/newhost/port-1.rrd");
            $this->assertDirectoryDoesNotExist("$rrd_dir/oldhost");

            RrdLocalFilesystem::purgeDirectory('newhost');
            $this->assertDirectoryDoesNotExist("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    #[DataProvider('unsafeHostnames')]
    public function testDirectoryPurgeRejectsUnsafeHostnames(string $hostname): void
    {
        $root = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        $rrd_dir = "$root/rrds";
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir($rrd_dir, 0775, true);
            touch("$root/keep");

            try {
                RrdLocalFilesystem::purgeDirectory($hostname);
                $this->fail('An unsafe hostname must be rejected');
            } catch (InvalidArgumentException) {
                $this->assertFileExists("$root/keep");
                $this->assertDirectoryExists($rrd_dir);
            }
        } finally {
            File::deleteDirectory($root);
        }
    }

    /** @return array<string, array{string}> */
    public static function unsafeHostnames(): array
    {
        return [
            'empty' => [''],
            'empty after bracket trimming' => ['[]'],
            'current directory' => ['.'],
            'parent directory' => ['..'],
            'relative traversal' => ['../other'],
            'backslash traversal' => ['..\\other'],
            'absolute path' => ['/other'],
            'nested path' => ['host/other'],
            'null byte' => ["host\0other"],
        ];
    }

    #[DataProvider('unsafeLocalOperations')]
    public function testLocalOperationsRejectUnsafePaths(string $operation): void
    {
        LibrenmsConfig::set('rrd_dir', sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid());
        LibrenmsConfig::set('rrd.enable', true);
        LibrenmsConfig::set('rrdcached', '');
        $device = new Device(['hostname' => 'example']);

        $this->expectException(InvalidArgumentException::class);

        match ($operation) {
            'file exists' => RrdLocalFilesystem::fileExists(RrdPath::make('..', 'file.rrd')),
            'directory exists' => RrdLocalFilesystem::checkDirExists(RrdPath::make('..')),
            'list files' => RrdLocalFilesystem::getRrdFiles('example', '..'),
            'purge files' => RrdLocalFilesystem::purgeFiles('example', '..\\file'),
            'windows absolute path' => RrdLocalFilesystem::purgeFiles('example', 'C:\\file'),
            'rename file source' => RrdLocalFilesystem::renameFile($device, '../file', 'new'),
            'rename file destination' => RrdLocalFilesystem::renameFile($device, 'old', '/file'),
            'rename device source' => RrdLocalFilesystem::renameDevice($this->renamedDevice('..', 'new')),
            'rename device destination' => RrdLocalFilesystem::renameDevice($this->renamedDevice('old', '..')),
            default => $this->fail("Unknown operation: $operation"),
        };
    }

    /** @return list<array{string}> */
    public static function unsafeLocalOperations(): array
    {
        return array_map(fn (string $operation): array => [$operation], [
            'file exists',
            'directory exists',
            'list files',
            'purge files',
            'windows absolute path',
            'rename file source',
            'rename file destination',
            'rename device source',
            'rename device destination',
        ]);
    }

    public function testFilesystemRejectsRenameToExistingDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        $eventlog = Mockery::mock(Eventlog::class);
        $eventlog->shouldReceive('_log')->once();
        $this->app->instance(Eventlog::class, $eventlog);
        $device = $this->renamedDevice('oldhost', 'newhost');

        try {
            mkdir("$rrd_dir/oldhost", 0775, true);
            mkdir("$rrd_dir/newhost");

            try {
                RrdLocalFilesystem::renameDevice($device);
                $this->fail('An existing destination must prevent the rename');
            } catch (HostRenameException) {
                $this->assertSame('oldhost', $device->hostname);
                $this->assertDirectoryExists("$rrd_dir/oldhost");
                $this->assertDirectoryExists("$rrd_dir/newhost");
            }
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemRestoresHostnameWhenDirectoryRenameFails(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        $device = $this->renamedDevice('oldhost', 'newhost');
        $eventlog = Mockery::mock(Eventlog::class);
        $eventlog->shouldReceive('_log')->once()->with(
            'Renaming of oldhost failed because the RRD directory rename failed',
            $device,
            'system',
            Severity::Error,
            null,
        );
        $this->app->instance(Eventlog::class, $eventlog);

        try {
            mkdir("$rrd_dir/oldhost", 0775, true);
            touch("$rrd_dir/oldhost/port-1.rrd");
            touch("$rrd_dir/newhost");

            try {
                RrdLocalFilesystem::renameDevice($device);
                $this->fail('A failed directory rename must throw');
            } catch (HostRenameException $e) {
                $this->assertSame('Renaming of oldhost failed', $e->getMessage());
                $this->assertSame('oldhost', $device->hostname);
                $this->assertFileExists("$rrd_dir/oldhost/port-1.rrd");
                $this->assertFileExists("$rrd_dir/newhost");
            }
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemRejectsRenameWithoutHostnameChange(): void
    {
        $device = new Device(['hostname' => 'oldhost']);
        $device->syncOriginal();

        $this->expectException(HostRenameException::class);
        $this->expectExceptionMessageIsOrContains('Cannot rename RRD directory without a hostname change');

        RrdLocalFilesystem::renameDevice($device);
    }

    public function testFilesystemRejectsRenameWithoutOriginalHostname(): void
    {
        $device = new Device(['hostname' => 'newhost']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid RRD hostname');

        RrdLocalFilesystem::renameDevice($device);
    }

    public function testFilesystemRejectsRenameWithoutNewHostname(): void
    {
        $device = new Device(['hostname' => 'oldhost']);
        $device->syncOriginal();
        $device->fill(['hostname' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid RRD hostname');

        RrdLocalFilesystem::renameDevice($device);
    }

    public function testFilesystemRenamesDirectoryUsingNumericHostnames(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        $device = new Device(['hostname' => 123]);
        $device->syncOriginal();
        $device->fill(['hostname' => 456]);

        try {
            mkdir("$rrd_dir/123", 0775, true);
            touch("$rrd_dir/123/port-1.rrd");

            RrdLocalFilesystem::renameDevice($device);

            $this->assertFileExists("$rrd_dir/456/port-1.rrd");
            $this->assertDirectoryDoesNotExist("$rrd_dir/123");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    private function renamedDevice(string $oldName, string $newName): Device
    {
        $device = new Device(['hostname' => $oldName]);
        $device->syncOriginal();
        $device->hostname = $newName;

        return $device;
    }

    public function testRenameFile(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        $eventlog = Mockery::mock(Eventlog::class);
        $eventlog->shouldReceive('_log');
        $this->app->instance(Eventlog::class, $eventlog);
        $device = new Device(['hostname' => 'renamehost']);

        try {
            mkdir("$rrd_dir/renamehost", 0777, true);
            touch("$rrd_dir/renamehost/bgp-2001_0db8_0000_0000_0000_0000_0000_0001.rrd");

            $this->assertTrue(RrdLocalFilesystem::renameFile($device, 'bgp-2001_0db8_0000_0000_0000_0000_0000_0001', ['bgp', '2001:db8::1']));
            $this->assertFileDoesNotExist("$rrd_dir/renamehost/bgp-2001_0db8_0000_0000_0000_0000_0000_0001.rrd");
            $this->assertFileExists("$rrd_dir/renamehost/bgp-2001_db8__1.rrd");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testRenameFileRemoteRrdcachedNotifiesOnce(): void
    {
        $remote_files = ['remotehost/toner-Black.rrd'];
        $events = $this->fakeRemoteRrdcached($remote_files);
        $device = new Device(['hostname' => 'remotehost']);
        $this->assertTrue(RrdLocalFilesystem::renameFile($device, ['toner', 'Black'], ['toner', 'black', '1']));
        $remote_files[] = 'remotehost/toner-black-1.rrd'; // created by the first write
        $this->assertTrue(RrdLocalFilesystem::renameFile($device, ['toner', 'Black'], ['toner', 'black', '1']));

        $this->assertSame(['Unable to rename remotehost/toner-Black.rrd to remotehost/toner-black-1.rrd on remote rrdcached server, rename manually to keep history'], $events->getArrayCopy());
    }

    public function testRenameFileRemoteRrdcachedNoOldFile(): void
    {
        $remote_files = [];
        $events = $this->fakeRemoteRrdcached($remote_files);

        $this->assertTrue(RrdLocalFilesystem::renameFile(new Device(['hostname' => 'remotehost']), ['toner', 'Black'], ['toner', 'black', '1']));

        $this->assertCount(0, $events);
    }

    public function testRenameFileNoRrdcachedDoesNotQueryRrdtool(): void
    {
        $remote_files = ['localhost/toner-Black.rrd'];
        $events = $this->fakeRemoteRrdcached($remote_files);
        LibrenmsConfig::set('rrdcached', '');

        $this->assertTrue(RrdLocalFilesystem::renameFile(new Device(['hostname' => 'localhost']), ['toner', 'Black'], ['toner', 'black', '1']));

        $this->assertCount(0, $events);
    }

    /**
     * Fake a remote rrdcached server holding $remote_files (relative paths) and collect eventlog messages
     *
     * @param  string[]  $remote_files
     * @return \ArrayObject<int, string>
     */
    private function fakeRemoteRrdcached(array &$remote_files): \ArrayObject
    {
        LibrenmsConfig::set('rrd_dir', sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid());
        LibrenmsConfig::set('rrdcached', 'rrdcached.example.com:42217');
        LibrenmsConfig::set('rrdtool_version', '1.7');

        $process = Mockery::mock(RrdProcess::class);
        $process->shouldReceive('run')->andReturnUsing(function (string $command) use (&$remote_files): string {
            $this->assertNotSame('', LibrenmsConfig::get('rrdcached'), 'rrdtool should not be queried without rrdcached');
            $file = explode(' ', $command)[1];
            if (! in_array($file, $remote_files)) {
                throw new RrdNotFoundException("rrdcached@rrdcached.example.com:42217: RRD Error: opening '$file': No such file or directory");
            }

            return '1798761600';
        });
        $process->shouldReceive('stop');
        $this->app->bind(RrdProcess::class, fn () => $process);

        /** @var \ArrayObject<int, string> $events */
        $events = new \ArrayObject();
        $eventlog = Mockery::mock(Eventlog::class);
        $eventlog->shouldReceive('_log')->andReturnUsing(function (string $text) use ($events): void {
            $events[] = $text;
        });
        $this->app->instance(Eventlog::class, $eventlog);

        return $events;
    }

    public function testCheckDirExistsCreatesDirectory(): void
    {
        $this->checkDirExistsCreates('');
    }

    public function testCheckDirExistsCreatesDirectoryWithRrdcached(): void
    {
        $this->checkDirExistsCreates('unix:/var/run/rrdcached.sock');
    }

    public function testCheckDirExistsDoesNotCreateDirectoryWhenRrdIsDisabled(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', '');
        LibrenmsConfig::set('rrd.enable', false);

        try {
            $this->assertFalse(RrdLocalFilesystem::checkDirExists(RrdPath::make('newhost')));
            $this->assertDirectoryDoesNotExist("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testCheckDirExistsSkipsRemoteBackend(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', 'rrdcached.example.com:42217');

        try {
            $this->assertTrue(RrdLocalFilesystem::checkDirExists(RrdPath::make('newhost')));
            $this->assertDirectoryDoesNotExist("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testCheckDirExistsFailure(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        touch($rrd_dir); // a file where the directory should be prevents creation
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            LibrenmsConfig::set('rrdcached', '');
            $this->assertFalse(RrdLocalFilesystem::checkDirExists(RrdPath::make('newhost')));

            // failure is expected with a remote rrdcached
            LibrenmsConfig::set('rrdcached', 'rrdcached.example.com:42217');
            $this->assertTrue(RrdLocalFilesystem::checkDirExists(RrdPath::make('newhost')));
        } finally {
            unlink($rrd_dir);
        }
    }

    private function checkDirExistsCreates(string $rrdcached): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', $rrdcached);

        try {
            $this->assertTrue(RrdLocalFilesystem::checkDirExists(RrdPath::make('newhost')));
            $this->assertDirectoryExists("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }
}
