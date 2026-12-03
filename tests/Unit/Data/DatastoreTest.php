<?php

/**
 * DatastoreTest.php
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
use App\Data\TimeSeries\RrdFile;
use App\Data\TimeSeries\RrdLayout;
use App\Facades\LibrenmsConfig;
use App\Providers\DatastoreServiceProvider;
use LibreNMS\Data\Store\Datastore;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\Interfaces\Data\Datastore as DatastoreContract;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use WeakReference;

#[Group('datastores')]
final class DatastoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::forget([
            'graphite',
            'influxdb',
            'influxdbv2',
            'kafka',
            'opentsdb',
            'prometheus',
            'rrd',
        ]);
    }

    public function testDefaultInitialization(): void
    {
        $ds = $this->app->make('Datastore');
        $stores = $ds->getStores();
        $this->assertCount(1, $stores, 'Incorrect number of default stores enabled');

        $this->assertEquals(\LibreNMS\Data\Store\Rrd::class, $stores[0]::class, 'The default enabled store should be Rrd');
    }

    public function testInitialization(): void
    {
        LibrenmsConfig::set('rrd.enable', false);
        LibrenmsConfig::set('graphite.enable', true);
        LibrenmsConfig::set('influxdb.enable', true);
        LibrenmsConfig::set('influxdbv2.enable', true);
        LibrenmsConfig::set('opentsdb.enable', true);
        LibrenmsConfig::set('prometheus.enable', true);
        LibrenmsConfig::set('kafka.enable', false);

        $ds = $this->app->make('Datastore');
        $stores = $ds->getStores();
        $this->assertCount(5, $stores, 'Incorrect number of default stores enabled');

        $enabled = array_map(get_class(...), $stores);

        $expected_enabled = [
            \LibreNMS\Data\Store\Graphite::class,
            \LibreNMS\Data\Store\InfluxDB::class,
            \LibreNMS\Data\Store\InfluxDBv2::class,
            \LibreNMS\Data\Store\OpenTSDB::class,
            \LibreNMS\Data\Store\Prometheus::class,
        ];

        $this->assertEquals($expected_enabled, $enabled, 'Expected all non-default stores to be initialized');
    }

    public function testReset(): void
    {
        $rrd = WeakReference::create($this->app->make('Datastore')->getStores()[0]);
        $this->assertSame($rrd->get(), \App\Facades\Rrd::getFacadeRoot(), 'Facade should resolve the same Rrd instance');

        DatastoreServiceProvider::reset($this->app);

        $this->assertNull($rrd->get(), 'Rrd should be released (and terminated) by reset');

        LibrenmsConfig::set('rrd.enable', false);
        LibrenmsConfig::set('graphite.enable', true);

        $stores = $this->app->make('Datastore')->getStores();
        $this->assertEquals([\LibreNMS\Data\Store\Graphite::class], array_map(get_class(...), $stores), 'Datastore should be rebuilt from the current config');
    }

    public function testCleanedUpMetricsAreWrittenUnderTheNamesTheyHad(): void
    {
        $metric = new MetricIdentity('processor', ['hostname' => 'localhost', 'type' => 'hr', 'index' => 1]);
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()
            ->with('processors', ['usage' => 5], ['processor_type' => 'hr', 'processor_index' => 1], ['rrd_def' => 'def', 'rrd_name' => ['processor', 'hr', '1']]);

        new Datastore([$store])->write($metric->measurement, ['usage' => 5], $metric->tags, ['metric' => $metric, 'rrd_def' => 'def']);
    }

    public function testApplicationsAreWrittenAsTheyWereBeforeIdentities(): void
    {
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'ntp-client', 'app_id' => 5]);
        $store = Mockery::mock(DatastoreContract::class);
        // the tags and meta the ntp-client poller passed to put() before it wrote by identity
        $store->shouldReceive('write')->once()
            ->with('app', ['offset' => 1.5], ['name' => 'ntp-client', 'app_id' => 5], ['rrd_def' => 'def', 'rrd_name' => ['app', 'ntp-client', '5']]);

        new Datastore([$store])->write($metric->measurement, ['offset' => 1.5], $metric->tags, ['metric' => $metric, 'rrd_def' => 'def']);
    }

    public function testOslvMonitorIsWrittenAStatAtATime(): void
    {
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'oslv_monitor', 'app_id' => 5, 'oslvm' => 'www1']);
        $gauge = RrdDefinition::make()->addDataset('data', 'GAUGE', 0);
        $store = Mockery::mock(DatastoreContract::class);
        // the writes the oslv_monitor poller made with put() before it wrote by identity
        $store->shouldReceive('write')->once()->ordered()
            ->with('app', ['data' => 100], ['name' => 'oslv_monitor', 'app_id' => 5], ['rrd_name' => ['app', 'oslv_monitor', '5', 'oslvm___www1___rss'], 'rrd_def' => $gauge]);
        $store->shouldReceive('write')->once()->ordered()
            ->with('app', ['data' => 200], ['name' => 'oslv_monitor', 'app_id' => 5], ['rrd_name' => ['app', 'oslv_monitor', '5', 'oslvm___www1___vsz'], 'rrd_def' => $gauge]);

        new Datastore([$store])->write($metric->measurement, ['rss' => 100, 'vsz' => 200], $metric->tags, ['metric' => $metric]);
    }

    public function testMetricsSpreadOverFilesHoldingSeveralFieldsAreWrittenAFileAtATime(): void
    {
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'example', 'app_id' => 5]);
        $memory = RrdDefinition::make()->addDataset('rss', 'GAUGE', 0)->addDataset('vsz', 'GAUGE', 0);
        $io = RrdDefinition::make()->addDataset('read', 'DERIVE', 0);
        $names = Mockery::mock(MetricNames::class)->makePartial();
        $names->shouldReceive('rrdLayoutOf')->andReturn(new RrdLayout([
            RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['rss' => 'rss', 'vsz' => 'vsz'], $memory),
            RrdFile::of(['app', '{name}', '{app_id}', 'io'], ['read' => 'read'], $io),
        ]));
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->ordered()
            ->with('app', ['rss' => 1, 'vsz' => 3], ['name' => 'example', 'app_id' => 5], ['rrd_name' => ['app', 'example', '5', 'mem'], 'rrd_def' => $memory]);
        $store->shouldReceive('write')->once()->ordered()
            ->with('app', ['read' => 2], ['name' => 'example', 'app_id' => 5], ['rrd_name' => ['app', 'example', '5', 'io'], 'rrd_def' => $io]);

        new Datastore([$store], $names)->write($metric->measurement, ['rss' => 1, 'read' => 2, 'vsz' => 3], $metric->tags, ['metric' => $metric]);
    }

    public function testCanonicalMetricsSpreadOverFilesAreOneWrite(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', true);
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'oslv_monitor', 'app_id' => 5, 'oslvm' => 'www1']);
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->with('app', ['rss' => 100, 'vsz' => 200], $metric->tags, ['metric' => $metric]);

        new Datastore([$store])->write($metric->measurement, ['rss' => 100, 'vsz' => 200], $metric->tags, ['metric' => $metric]);
    }

    public function testCanonicalMetricsAreWrittenAsIdentified(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', true);
        $metric = new MetricIdentity('processor', ['hostname' => 'localhost', 'type' => 'hr', 'index' => 1]);
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->with('processor', ['usage' => 5], $metric->tags, ['metric' => $metric]);

        new Datastore([$store])->write($metric->measurement, ['usage' => 5], $metric->tags, ['metric' => $metric]);
    }

    public function testMetricsThatWereAlwaysCleanAreWrittenAsIdentified(): void
    {
        $metric = new MetricIdentity('vm.cpu', ['cluster' => 'proxmox-abc', 'id' => 100]);
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->once()->with('vm.cpu', ['usage' => 5], $metric->tags, ['metric' => $metric]);

        new Datastore([$store])->write($metric->measurement, ['usage' => 5], $metric->tags, ['metric' => $metric]);
    }
}
