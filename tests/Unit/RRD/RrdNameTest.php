<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\RRD;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\File;
use LibreNMS\Data\Store\Rrd as RrdStore;
use LibreNMS\Exceptions\HostRenameException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\RRD\RrdFileManager;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\RRD\RrdPath;
use LibreNMS\RRD\RrdProcess;
use LibreNMS\Tests\TestCase;
use Mockery;

final class RrdNameTest extends TestCase
{
    public function testLegacyPortPollingUsesRrdNaming(): void
    {
        $stored_rrd_name = null;
        $datastore = Mockery::mock();
        $datastore->shouldReceive('put')->once()->withArgs(function ($device, $measurement, $tags) use (&$stored_rrd_name): bool {
            $stored_rrd_name = $tags['rrd_name'] ?? null;

            return true;
        });
        $this->app->instance('Datastore', $datastore);

        $device = ['os' => 'ios', 'hostname' => 'test'];
        $port_id = 17;
        $port = ['ifName' => 'Gi0/1'];
        $cisco_if_extension_oids = ['cieIfInRuntsErrs'];
        $this_port = ['cieIfInRuntsErrs' => 0];

        require base_path('includes/polling/ports/cisco-if-extension.inc.php');

        $this->assertSame('port-id17-cie', $stored_rrd_name);
    }

    public function testFilesystemPathsAndPrefixPurge(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', '');
        LibrenmsConfig::set('rrd.enable', true);

        try {
            $device = new Device(['hostname' => 'example']);
            RrdFileManager::initStorage($device);
            $path = RrdNaming::name('example', ['port', 1]);
            $this->assertSame('example/port-1.rrd', $path->relativePath());
            touch($path->fullPath());
            touch("$rrd_dir/example/port-1-errors.rrd");
            touch("$rrd_dir/example/port-2.rrd");

            $this->assertTrue(Rrd::checkRrdExists($path));
            $this->assertSame(['example/port-1-errors.rrd', 'example/port-1.rrd'], Rrd::getRrdFiles('example', 'port-1'));
            RrdFileManager::purge('example', 'port-1');
            $this->assertFileDoesNotExist($path->fullPath());
            $this->assertFileDoesNotExist("$rrd_dir/example/port-1-errors.rrd");
            $this->assertFileExists("$rrd_dir/example/port-2.rrd");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemRenameWithoutExistingDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        $this->assertTrue(RrdFileManager::renameDevice(new Device(['hostname' => 'newhost']), 'oldhost', 'newhost'));
        $this->assertDirectoryDoesNotExist($rrd_dir);
    }

    public function testFilesystemRenamesAndDeletesDeviceDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);

        try {
            mkdir("$rrd_dir/oldhost", 0775, true);
            touch("$rrd_dir/oldhost/port-1.rrd");

            $this->assertTrue(RrdFileManager::renameDevice(new Device(['hostname' => 'newhost']), 'oldhost', 'newhost'));
            $this->assertFileExists("$rrd_dir/newhost/port-1.rrd");
            $this->assertDirectoryDoesNotExist("$rrd_dir/oldhost");

            RrdFileManager::deleteDevice('newhost');
            $this->assertDirectoryDoesNotExist("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }

    public function testFilesystemRejectsRenameToExistingDirectory(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        $eventlog = Mockery::mock(Eventlog::class);
        $eventlog->shouldReceive('_log')->once();
        $this->app->instance(Eventlog::class, $eventlog);
        $device = new Device(['hostname' => 'newhost']);

        try {
            mkdir("$rrd_dir/oldhost", 0775, true);
            mkdir("$rrd_dir/newhost");

            try {
                RrdFileManager::renameDevice($device, 'oldhost', 'newhost');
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

    public function testFilesystemUsesRemoteBackendAndRecordsStatistics(): void
    {
        $path = RrdPath::make('remotehost', 'port-1.rrd');
        $backend = Mockery::mock(RrdBackendInterface::class);
        $backend->shouldReceive('remote')->twice()->andReturn(true);
        $backend->shouldReceive('last')->once()->with($path)->andReturn(123);
        $backend->shouldReceive('list')->once()->with('remotehost', 'port')->andReturn([$path]);
        $this->app->instance(RrdBackendInterface::class, $backend);
        $store = $this->app->make(RrdStore::class);

        $this->assertTrue(Rrd::checkRrdExists($path));
        $this->assertSame(['remotehost/port-1.rrd'], Rrd::getRrdFiles('remotehost', 'port'));
        $this->assertSame(2, $store->getStats()->getTotalCount());
    }

    public function testPath(): void
    {
        $testpath = RrdNaming::name('pswcs07.wcs.network', ['storage', 'hrstorage', 'C:\ Label: Serial Number 7e9e7a18']);
        $this->assertSame('pswcs07.wcs.network/storage-hrstorage-C___Label__Serial_Number_7e9e7a18.rrd', (string) $testpath);
        $this->assertSame((string) $testpath, $testpath->relativePath());
        $this->assertSame(rtrim(LibrenmsConfig::get('rrd_dir'), '/') . '/pswcs07.wcs.network/storage-hrstorage-C___Label__Serial_Number_7e9e7a18.rrd', $testpath->fullPath());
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

            $this->assertTrue(RrdFileManager::renameFile($device, 'bgp-2001_0db8_0000_0000_0000_0000_0000_0001', ['bgp', '2001:db8::1']));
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
        $this->assertTrue(RrdFileManager::renameFile($device, ['toner', 'Black'], ['toner', 'black', '1']));
        $remote_files[] = 'remotehost/toner-black-1.rrd'; // created by the first write
        $this->assertTrue(RrdFileManager::renameFile($device, ['toner', 'Black'], ['toner', 'black', '1']));

        $this->assertSame(['Unable to rename remotehost/toner-Black.rrd to remotehost/toner-black-1.rrd on remote rrdcached server, rename manually to keep history'], $events->getArrayCopy());
    }

    public function testRenameFileRemoteRrdcachedNoOldFile(): void
    {
        $remote_files = [];
        $events = $this->fakeRemoteRrdcached($remote_files);

        $this->assertTrue(RrdFileManager::renameFile(new Device(['hostname' => 'remotehost']), ['toner', 'Black'], ['toner', 'black', '1']));

        $this->assertCount(0, $events);
    }

    public function testRenameFileNoRrdcachedDoesNotQueryRrdtool(): void
    {
        $remote_files = ['localhost/toner-Black.rrd'];
        $events = $this->fakeRemoteRrdcached($remote_files);
        LibrenmsConfig::set('rrdcached', '');

        $this->assertTrue(RrdFileManager::renameFile(new Device(['hostname' => 'localhost']), ['toner', 'Black'], ['toner', 'black', '1']));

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

    public function testCheckDirExistsSkipsRemoteBackend(): void
    {
        $rrd_dir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        LibrenmsConfig::set('rrd_dir', $rrd_dir);
        LibrenmsConfig::set('rrdcached', 'rrdcached.example.com:42217');

        try {
            $this->assertTrue(RrdFileManager::checkDirExists(RrdPath::make('newhost')));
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
            $this->assertFalse(RrdFileManager::checkDirExists(RrdPath::make('newhost')));

            // failure is expected with a remote rrdcached
            LibrenmsConfig::set('rrdcached', 'rrdcached.example.com:42217');
            $this->assertTrue(RrdFileManager::checkDirExists(RrdPath::make('newhost')));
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
            $this->assertTrue(RrdFileManager::checkDirExists(RrdPath::make('newhost')));
            $this->assertDirectoryExists("$rrd_dir/newhost");
        } finally {
            File::deleteDirectory($rrd_dir);
        }
    }
}
