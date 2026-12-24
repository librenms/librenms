<?php

declare(strict_types=1);

/**
 * InfluxStoreTest.php *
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
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Carbon\Carbon;
use InfluxDB\Point;
use LibreNMS\Data\Store\InfluxDB;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

#[Group('datastores')]
final class InfluxDBStoreTest extends TestCase
{
    public function testBadSettings(): void
    {
        LibrenmsConfig::set('influxdb.host', '');
        LibrenmsConfig::set('influxdb.port', 'abc');
        $influx = new InfluxDB(InfluxDB::createFromConfig());

        \Log::shouldReceive('debug');
        \Log::shouldReceive('error')->once()->with('InfluxDB batch write failed: Unable to parse URI: http://:0');
        $influx->write('fake', ['one' => 1]);
    }

    public function testMissingDatabaseIsLoggedAndLaterWritesContinue(): void
    {
        $responses = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(404, [], '{"error":"database not found: \"librenms\""}'),
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        $requests = [];
        $stack = \GuzzleHttp\HandlerStack::create($responses);
        $stack->push(\GuzzleHttp\Middleware::history($requests));
        $client = new \InfluxDB\Client('localhost');
        $client->setDriver(new \InfluxDB\Driver\Guzzle(new \GuzzleHttp\Client(['handler' => $stack])));
        $log = new \Monolog\Handler\TestHandler;
        \Log::swap(new \Illuminate\Log\Logger(new \Monolog\Logger('test', [$log])));
        LibrenmsConfig::set('influxdb.batch_size', 1);
        $store = new InfluxDB($client->selectDB('librenms'));
        $meta = ['device' => new Device(['hostname' => 'testhost'])];

        $store->write('testmeasure', ['value' => 1], [], $meta);
        $this->assertTrue($log->hasErrorThatContains('InfluxDB batch write failed: HTTP Code 404'));
        $this->assertTrue($log->hasErrorThatContains('database not found: \"librenms\"'));

        $store->write('testmeasure', ['value' => 2], [], $meta);
        $this->assertCount(2, $requests);
        $this->assertStringContainsString('value=2', (string) $requests[1]['request']->getBody());
        $this->assertStringNotContainsString('value=1', (string) $requests[1]['request']->getBody());
        $this->assertCount(1, $log->getRecords());
    }

    #[TestWith(['s', 's', 1700000000])]
    #[TestWith(['n', 'n', '1700000000123456000'])]
    #[TestWith(['server', 'n', null])]
    public function testSimpleWrite(string $setting, string $precision, int|string|null $timestamp): void
    {
        $this->travelTo(Carbon::createFromTimestampUTC('1700000000.123456'));
        LibrenmsConfig::set('influxdb.precision', $setting);

        // Create a mock of the Random Interface
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldNotReceive('exists');
        $mock->shouldNotReceive('create');
        $influx = new InfluxDB($mock);

        $device = new Device(['hostname' => 'testhost']);
        $measurement = 'testmeasure';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 234234.0, 'ifOut' => 53453.0];
        $meta = ['device' => $device];

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(function ($points) use ($measurement, $tags, $fields, $device, $timestamp): bool {
                if (! is_array($points) || count($points) !== 1) {
                    return false;
                }
                $point = $points[0];

                return $point instanceof Point
                    && $point->getMeasurement() === $measurement
                    && $point->getTags() == (['hostname' => $device->hostname] + $tags)
                    && $point->getFields() == $fields
                    && $point->getTimestamp() === $timestamp;
            }), $precision)
            ->once();
        $influx->write($measurement, $fields, $tags, $meta);
    }

    public function testNullFieldsAreSkipped(): void
    {
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldReceive('exists')->andReturn(true);
        $influx = new InfluxDB($mock);

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(fn ($points): bool => $points[0] instanceof Point
                && $points[0]->getFields() == ['ifIn' => 5.0]), 's')
            ->once();
        $influx->write('testmeasure', ['ifIn' => 5, 'ifInBroadcastPkts' => null], [], ['device' => new Device(['hostname' => 'testhost'])]);
    }

    public function testBooleanFieldsAreWrittenAsFloats(): void
    {
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldReceive('exists')->andReturn(true);
        $influx = new InfluxDB($mock);

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(fn ($points): bool => $points[0] instanceof Point
                && $points[0]->getFields() === ['up' => 1.0, 'down' => 0.0]), 's')
            ->once();
        $influx->write('testmeasure', ['up' => true, 'down' => false], [], ['device' => new Device(['hostname' => 'testhost'])]);
    }

    public function testStringFieldsAreWrittenAndUnknownSkipped(): void
    {
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldReceive('exists')->andReturn(true);
        $influx = new InfluxDB($mock);

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(fn ($points): bool => $points[0] instanceof Point
                && $points[0]->getFields() === ['state' => '"online"']), 's')
            ->once();
        $influx->write('testmeasure', ['state' => 'online', 'unknown' => 'U', 'empty' => ''], [], ['device' => new Device(['hostname' => 'testhost'])]);
    }

    public function testZeroTagValuesAreKeptAndEmptyTagValuesAreBlank(): void
    {
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $influx = new InfluxDB($mock);
        $tags = ['ifIndex' => 0, 'sensor_index' => '0', 'ifAlias' => null, 'ifName' => ''];
        $expected = ['hostname' => 'testhost', 'ifIndex' => 0, 'sensor_index' => '0', 'ifAlias' => '_blank_', 'ifName' => '_blank_'];

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(fn ($points): bool => $points[0] instanceof Point && $points[0]->getTags() === $expected), 's')
            ->once();
        $influx->write('testmeasure', ['value' => 1.0], $tags, ['device' => new Device(['hostname' => 'testhost'])]); // @phpstan-ignore argument.type (null tags are outside the contract but still sent by callers)
        $influx->terminate();
    }

    public function testMetricIdentityTagsReplaceTheDeviceHostname(): void
    {
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldReceive('exists')->andReturn(true);
        $influx = new InfluxDB($mock);
        $metric = new MetricIdentity('vm.cpu', ['cluster' => 'pve-cluster', 'type' => 'qemu', 'id' => 100]);

        $mock->shouldReceive('writePoints')
            ->with(\Mockery::on(fn ($points): bool => $points[0] instanceof Point && $points[0]->getTags() == ['cluster' => 'pve-cluster', 'type' => 'qemu', 'id' => '100']), 's')
            ->once();
        $influx->write($metric->measurement, ['usage' => 5.0], $metric->tags, ['device' => new Device(['hostname' => 'pve1']), 'metric' => $metric]);
        $influx->terminate();
    }

    public function testFilteredMeasurementsAllowed(): void
    {
        LibrenmsConfig::set('influxdb.measurements', ['testmeasure', 'anothermeasure']);

        // Create a mock of the Random Interface
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldNotReceive('exists');
        $mock->shouldNotReceive('create');
        $influx = new InfluxDB($mock);

        $device = new Device(['hostname' => 'testhost']);
        $measurement = 'testmeasure';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 234234.0, 'ifOut' => 53453.0];
        $meta = ['device' => $device];

        $mock->shouldReceive('writePoints')->once();
        $influx->write($measurement, $fields, $tags, $meta);
    }

    public function testFilteredMeasurementsRejected(): void
    {
        LibrenmsConfig::set('influxdb.measurements', ['anothermeasure', 'yetanothermeasure']);

        // Create a mock of the Random Interface
        $mock = \Mockery::mock(\InfluxDB\Database::class);
        $mock->shouldNotReceive('exists');
        $mock->shouldNotReceive('create');
        $influx = new InfluxDB($mock);

        $device = new Device(['hostname' => 'testhost']);
        $measurement = 'testmeasure';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 234234.0, 'ifOut' => 53453.0];
        $meta = ['device' => $device];

        $mock->shouldReceive('writePoints')->never();
        $influx->write($measurement, $fields, $tags, $meta);
    }
}
