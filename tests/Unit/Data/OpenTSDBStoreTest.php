<?php

declare(strict_types=1);

/**
 * OpenTSDBStoreTest.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit\Data;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Carbon\Carbon;
use LibreNMS\Data\Store\OpenTSDB;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('datastores')]
final class OpenTSDBStoreTest extends TestCase
{
    protected $timestamp = 1190464400;

    protected function setUp(): void
    {
        parent::setUp();

        // fix the date
        Carbon::setTestNow(Carbon::createFromTimestampUTC($this->timestamp));
        LibrenmsConfig::set('opentsdb.enable', true);
    }

    protected function tearDown(): void
    {
        // restore Carbon:now() to normal
        Carbon::setTestNow();
        LibrenmsConfig::set('opentsdb.enable', false);

        parent::tearDown();
    }

    public function testSocketConnectError(): void
    {
        $mockFactory = \Mockery::mock(\Socket\Raw\Factory::class);

        $mockFactory->shouldReceive('createClient')
            ->andThrow(\Socket\Raw\Exception::class, 'Failed to handle connect exception')->once();

        new OpenTSDB($mockFactory);
    }

    public function testSocketWriteError(): void
    {
        $mockSocket = \Mockery::mock(\Socket\Raw\Socket::class);
        $opentsdb = $this->mockOpenTSDB($mockSocket);

        $mockSocket->shouldReceive('write')
            ->andThrow(\Socket\Raw\Exception::class, 'Did not handle socket exception')->once();

        $opentsdb->write('fake', ['one' => 1]);
    }

    public function testSimpleWrite(): void
    {
        $mockSocket = \Mockery::mock(\Socket\Raw\Socket::class);
        $opentsdb = $this->mockOpenTSDB($mockSocket);

        $measurement = 'testmeasure';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 234234, 'ifOut' => 53453];
        $meta = ['device' => new Device(['hostname' => 'testhost'])];

        $mockSocket->shouldReceive('write')
            ->with("put net.testmeasure $this->timestamp 234234.000000 hostname=testhost ifName=testifname type=testtype key=ifIn\n")->once();
        $mockSocket->shouldReceive('write')
            ->with("put net.testmeasure $this->timestamp 53453.000000 hostname=testhost ifName=testifname type=testtype key=ifOut\n")->once();
        $opentsdb->write($measurement, $fields, $tags, $meta);
    }

    public function testZeroTagValuesAreKeptAndEmptyTagValuesAreDropped(): void
    {
        $mockSocket = \Mockery::mock(\Socket\Raw\Socket::class);
        $opentsdb = $this->mockOpenTSDB($mockSocket);

        $tags = ['ifIndex' => 0, 'sensor_index' => '0', 'ifAlias' => null, 'ifName' => ''];
        $meta = ['device' => new Device(['hostname' => 'testhost'])];

        $mockSocket->shouldReceive('write')
            ->with("put net.testmeasure $this->timestamp 1.000000 hostname=testhost ifIndex=0 sensor_index=0 key=value\n")->once();
        $opentsdb->write('testmeasure', ['value' => 1], $tags, $meta); // @phpstan-ignore argument.type (null tags are outside the contract but still sent by callers)
    }

    public function testMetricIdentityTagsReplaceTheDeviceHostname(): void
    {
        $mockSocket = \Mockery::mock(\Socket\Raw\Socket::class);
        $opentsdb = $this->mockOpenTSDB($mockSocket);
        $meta = ['device' => new Device(['hostname' => 'pve1'])];

        $host = new MetricIdentity('vm.cpu', ['hostname' => 'pve1', 'type' => 'qemu', 'id' => 100]);
        $cluster = new MetricIdentity('vm.cpu', ['cluster' => 'pve-cluster', 'type' => 'qemu', 'id' => 100]);

        $mockSocket->shouldReceive('write')
            ->with("put net.vm.cpu $this->timestamp 5.000000 hostname=pve1 type=qemu id=100 key=usage\n")->once();
        $mockSocket->shouldReceive('write')
            ->with("put net.vm.cpu $this->timestamp 5.000000 cluster=pve-cluster type=qemu id=100 key=usage\n")->once();

        $opentsdb->write($host->measurement, ['usage' => 5], $host->tags, [...$meta, 'metric' => $host]);
        $opentsdb->write($cluster->measurement, ['usage' => 5], $cluster->tags, [...$meta, 'metric' => $cluster]);
    }

    public function testPortWrite(): void
    {
        $mockSocket = \Mockery::mock(\Socket\Raw\Socket::class);
        $opentsdb = $this->mockOpenTSDB($mockSocket);

        // test that device is used from DeviceCache::getPrimary()
        $device = new Device(['hostname' => 'testhost']);
        $device->device_id = 42;
        DeviceCache::fake($device);
        DeviceCache::setPrimary($device->device_id);

        $measurement = 'ports';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 897238, 'ifOut' => 2342];

        $mockSocket->shouldReceive('write')
            ->with("put net.port.ifin $this->timestamp 897238.000000 hostname=testhost ifName=testifname type=testtype\n")->once();
        $mockSocket->shouldReceive('write')
            ->with("put net.port.ifout $this->timestamp 2342.000000 hostname=testhost ifName=testifname type=testtype\n")->once();
        $opentsdb->write($measurement, $fields, $tags);
    }

    /**
     * @param  mixed  $mockSocket
     * @return OpenTSDB
     */
    private function mockOpenTSDB($mockSocket): OpenTSDB
    {
        $mockFactory = \Mockery::mock(\Socket\Raw\Factory::class);

        $mockFactory->shouldReceive('createClient')
            ->andReturn($mockSocket);

        return new OpenTSDB($mockFactory);
    }
}
