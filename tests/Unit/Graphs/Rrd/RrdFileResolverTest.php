<?php

namespace LibreNMS\Tests\Unit\Graphs\Rrd;

use App\Data\TimeSeries\LegacyMetric;
use App\Data\TimeSeries\MetricIdentity;
use App\Data\TimeSeries\RrdFile;
use App\Data\TimeSeries\RrdLayout;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Graphs\Rrd\RrdFileResolver;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\TestCase;
use Mockery;

class RrdFileResolverTest extends TestCase
{
    private RrdFileResolver $rrdFiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rrdFiles = new RrdFileResolver;
        Rrd::partialMock();
    }

    private function pathMatcher(string $relative): Mockery\Matcher\Closure
    {
        return Mockery::on(fn ($path) => $path instanceof RrdPath && $path->relativePath() === $relative);
    }

    private function renamed(): MetricIdentity
    {
        return new MetricIdentity('thing', ['hostname' => 'localhost', 'index' => 1]);
    }

    private function resolver(bool $canonical): RrdFileResolver
    {
        $names = $this->mock(MetricNames::class);
        $names->shouldReceive('isCanonical')->andReturn($canonical);
        $names->shouldReceive('rrdLayoutOf')->andReturnNull();
        $names->shouldReceive('legacyOf')->andReturn(new LegacyMetric('things', ['index' => 'thing_index'], ['things', 'id{index}']));

        return new RrdFileResolver;
    }

    public function test_it_names_files_after_the_measurement_in_the_hostname_directory(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/netstats-ip.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/netstats-ip.rrd', $this->rrdFiles->pathFor(new MetricIdentity('netstats-ip', ['hostname' => 'localhost'])));
    }

    public function test_it_names_files_after_the_measurement_and_other_tag_values(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/vm.cpu-qemu-100.rrd'))->once()->andReturn(true);

        $metric = new MetricIdentity('vm.cpu', ['hostname' => 'localhost', 'type' => 'qemu', 'id' => 100]);

        $this->assertSame('localhost/vm.cpu-qemu-100.rrd', $this->rrdFiles->pathFor($metric));
    }

    public function test_a_metric_without_a_hostname_is_kept_in_the_directory_of_its_first_tag(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('proxmox-abc/vm.cpu-qemu-100.rrd'))->once()->andReturn(true);

        $metric = new MetricIdentity('vm.cpu', ['cluster' => 'proxmox-abc', 'type' => 'qemu', 'id' => 100]);

        $this->assertSame('proxmox-abc/vm.cpu-qemu-100.rrd', $this->rrdFiles->pathFor($metric));
    }

    public function test_it_reads_the_legacy_file_the_poller_writes_to(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/things-id1.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/things-id1.rrd', $this->resolver(canonical: false)->pathFor($this->renamed()));
    }

    public function test_it_reads_the_canonical_file_when_metrics_are_canonical(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/thing-1.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/thing-1.rrd', $this->resolver(canonical: true)->pathFor($this->renamed()));
    }

    public function test_it_finds_a_file_that_is_still_stored_under_its_other_name(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/thing-1.rrd'))->once()->andReturn(false);
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/things-id1.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/things-id1.rrd', $this->resolver(canonical: true)->pathFor($this->renamed()));
    }

    public function test_it_returns_null_when_neither_file_exists(): void
    {
        Rrd::shouldReceive('checkRrdExists')->twice()->andReturn(false);

        $this->assertNull($this->resolver(canonical: false)->pathFor($this->renamed()));
    }

    public function test_processor_files_keep_their_name(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/processor-hr-1.rrd'))->once()->andReturn(true);

        $metric = new MetricIdentity('processor', ['hostname' => 'localhost', 'type' => 'hr', 'index' => 1]);

        $this->assertSame('localhost/processor-hr-1.rrd', $this->rrdFiles->pathFor($metric));
    }

    public function test_port_metrics_read_the_existing_port_file(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/port-id42.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/port-id42.rrd', $this->rrdFiles->pathFor(new MetricIdentity('port', ['hostname' => 'localhost', 'id' => 42])));
    }

    public function test_ping_reads_the_icmp_perf_file(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/icmp-perf.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/icmp-perf.rrd', $this->rrdFiles->pathFor(new MetricIdentity('ping', ['hostname' => 'localhost'])));
    }

    public function test_ipmi_sensors_read_the_sensor_file(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/sensor-voltage-ipmi-PSU_1.rrd'))->once()->andReturn(true);

        $metric = new MetricIdentity('sensor', ['hostname' => 'localhost', 'class' => 'voltage', 'type' => 'ipmi', 'descr' => 'PSU 1']);

        $this->assertSame('localhost/sensor-voltage-ipmi-PSU_1.rrd', $this->rrdFiles->pathFor($metric));
    }

    public function test_port_metrics_find_legacy_files_when_canonical_names_are_enabled(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', true);
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/port-42.rrd'))->once()->andReturn(false);
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/port-id42.rrd'))->once()->andReturn(true);

        $this->assertSame('localhost/port-id42.rrd', $this->rrdFiles->pathFor(new MetricIdentity('port', ['hostname' => 'localhost', 'id' => 42])));
    }

    public function test_metrics_that_kept_their_file_name_have_one_path(): void
    {
        $metric = new MetricIdentity('processor', ['hostname' => 'localhost', 'type' => 'hr', 'index' => 1]);

        $paths = array_map(fn (RrdPath $path) => $path->relativePath(), app(\LibreNMS\Data\Store\Rrd::class)->metricNames($metric));

        $this->assertSame(['localhost/processor-hr-1.rrd'], $paths);
    }

    public function test_it_checks_each_file_once(): void
    {
        $metric = new MetricIdentity('netstats-ip', ['hostname' => 'localhost']);
        Rrd::shouldReceive('checkRrdExists')->once()->andReturn(false);

        $this->assertNull($this->rrdFiles->pathFor($metric));
        $this->assertNull($this->rrdFiles->pathFor($metric));
    }

    public function test_metrics_in_one_file_ignore_the_field(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/app-ntp-client-5.rrd'))->once()->andReturn(true);
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'ntp-client', 'app_id' => 5]);

        $this->assertSame('localhost/app-ntp-client-5.rrd', $this->rrdFiles->pathFor($metric, 'offset'));
        $this->assertSame('localhost/app-ntp-client-5.rrd', $this->rrdFiles->pathFor($metric));
    }

    public function test_metrics_in_a_file_per_field_find_the_file_of_the_field(): void
    {
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/app-oslv_monitor-5-oslvm___www1___rss.rrd'))->once()->andReturn(true);
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/app-oslv_monitor-5-oslvm___www1___vsz.rrd'))->once()->andReturn(false);
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'oslv_monitor', 'app_id' => 5, 'oslvm' => 'www1']);

        $this->assertSame('localhost/app-oslv_monitor-5-oslvm___www1___rss.rrd', $this->rrdFiles->pathFor($metric, 'rss'));
        $this->assertNull($this->rrdFiles->pathFor($metric, 'vsz'));
        $this->assertNull($this->rrdFiles->pathFor($metric), 'a metric kept in several files has no file of its own');
    }

    public function test_metrics_in_files_holding_several_fields_find_the_file_holding_the_field(): void
    {
        $names = Mockery::mock(MetricNames::class)->makePartial();
        $names->shouldReceive('rrdLayoutOf')->andReturn(new RrdLayout([
            RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['rss' => 'rss', 'copy-on-write-faults' => 'cow_faults'], RrdDefinition::make()),
        ]));
        $this->app->instance(MetricNames::class, $names);
        Rrd::shouldReceive('checkRrdExists')->with($this->pathMatcher('localhost/app-example-5-mem.rrd'))->once()->andReturn(true);
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'example', 'app_id' => 5]);

        $this->assertSame('localhost/app-example-5-mem.rrd', $this->rrdFiles->pathFor($metric, 'copy-on-write-faults'));
        $this->assertSame('localhost/app-example-5-mem.rrd', $this->rrdFiles->pathFor($metric, 'rss'));
        $this->assertNull($this->rrdFiles->pathFor($metric, 'unknown'));
    }

    public function test_it_returns_null_without_tags_to_locate_the_file(): void
    {
        Rrd::shouldReceive('checkRrdExists')->never();

        $this->assertNull($this->rrdFiles->pathFor(new MetricIdentity('netstats-ip')));
        $this->assertNull($this->rrdFiles->pathFor(new MetricIdentity('netstats-ip', ['hostname' => ''])));
    }
}
