<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Device;

use App\Data\Graphing\Formula;
use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Graphs\Device\SlaJitterRttGraph;
use App\Graphs\Device\SlaLossGraph;
use App\Graphs\Device\SlaSpreadGraph;
use App\Graphs\GraphFactory;
use App\Graphs\Rrd\RrdFileResolver;
use App\Models\Device;
use App\Models\Sla;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Exceptions\InvalidGraphInput;
use LibreNMS\Exceptions\NoGraphData;
use LibreNMS\Exceptions\UnauthorizedGraph;
use LibreNMS\Tests\TestCase;
use Mockery\MockInterface;

final class SlaGraphsTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;
    private Sla $sla;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $this->device = Device::factory()->create();
        $this->sla = Sla::factory()->create(['device_id' => $this->device->device_id, 'sla_nr' => 7, 'rtt_type' => 'icmpEcho', 'tag' => 'uplink']);
    }

    /** @param array<string, mixed> $input */
    private function params(string $type, array $input = []): GraphParameters
    {
        return new GraphParameters(['type' => $type, 'device' => $this->device->device_id, 'id' => $this->sla->sla_id, ...$input]);
    }

    /** @param array<int, string> $missing measurement files that do not exist, as the file name */
    private function mockFiles(array $missing = []): void
    {
        $this->mock(RrdFileResolver::class, function (MockInterface $mock) use ($missing): void {
            $mock->shouldReceive('pathFor')->andReturnUsing(function ($metric) use ($missing): ?string {
                $file = implode('-', ['sla', $metric->tags['nr'], ...(isset($metric->tags['type']) ? [$metric->tags['type']] : [])]) . '.rrd';

                return in_array($file, $missing, true) ? null : "host/$file";
            });
        });
    }

    public function test_graph_names_resolve_to_the_classes(): void
    {
        $factory = new GraphFactory;

        $this->assertInstanceOf(SlaLossGraph::class, $factory->graphFor($this->params('device_sla_loss')));
        $this->assertInstanceOf(SlaSpreadGraph::class, $factory->graphFor($this->params('device_sla_spread')));
        $this->assertInstanceOf(SlaJitterRttGraph::class, $factory->graphFor($this->params('device_sla_jitter_rtt')));
    }

    public function test_loss_is_the_percent_of_lost_probes(): void
    {
        $graph = new SlaLossGraph($this->params('device_sla_loss'));
        $series = $graph->getSeries();

        $this->assertSame(['loss'], array_keys($series));
        $this->assertSame('sla', $series['loss']->metric->measurement);
        $this->assertSame(['hostname' => $this->device->hostname, 'nr' => 7, 'type' => 'icmpEcho'], $series['loss']->metric->tags);
        $this->assertInstanceOf(Formula::class, $series['loss']->field);
        $this->assertSame('%', $series['loss']->unit);
        $this->assertSame($this->device->display . '::SLA #7 uplink', $graph->getTitle());

        $this->mockFiles();
        $this->assertStringContainsString('CDEF:ds0=ds00f,ds01f,ds00f,+,/,100,*', (string) $graph->getDebugCommand());
    }

    public function test_spread_has_a_band_from_min_to_max_with_average_and_deviation(): void
    {
        $series = new SlaSpreadGraph($this->params('device_sla_spread'))->getSeries();

        $this->assertSame(['min', 'max', 'avg', 'stddev'], array_keys($series));
        $this->assertSame('MinRttUs', $series['min']->field);
        $this->assertSame('MinRttUs', $series['min']->minField);
        $this->assertSame('MaxRttUs', $series['min']->maxField);
        $this->assertTrue($series['min']->style->range);
        $this->assertSame('MaxRttUs', $series['max']->field);
        $this->assertSame('rtt', $series['avg']->field);
        $this->assertSame(['hostname' => $this->device->hostname, 'nr' => 7], $series['avg']->metric->tags);
        $this->assertSame('StdDevRttUs', $series['stddev']->field);
        $this->assertSame('ms', $series['stddev']->unit);
    }

    public function test_spread_skips_the_average_when_its_file_is_missing(): void
    {
        $this->mockFiles(['sla-7.rrd']);

        $command = new SlaSpreadGraph($this->params('device_sla_spread'))->getDebugCommand();

        $this->assertStringContainsString('host/sla-7-icmpEcho.rrd:MinRttUs:AVERAGE', (string) $command);
        $this->assertStringContainsString('host/sla-7-icmpEcho.rrd:StdDevRttUs:AVERAGE', (string) $command);
        $this->assertStringNotContainsString('host/sla-7.rrd', (string) $command);
    }

    public function test_jitter_draws_round_trip_and_peak_to_peak(): void
    {
        $series = new SlaJitterRttGraph($this->params('device_sla_jitter_rtt'))->getSeries();

        $this->assertSame(['jitter', 'peak'], array_keys($series));
        $this->assertSame('JitterRtt', $series['jitter']->field);
        $this->assertSame('PeakToPeakJitterRtt', $series['peak']->field);
        $this->assertSame(['hostname' => $this->device->hostname, 'nr' => 7, 'type' => 'jitter'], $series['jitter']->metric->tags);
    }

    public function test_missing_files_are_no_data_not_an_error(): void
    {
        $this->mockFiles(['sla-7-icmpEcho.rrd', 'sla-7-jitter.rrd', 'sla-7.rrd']);

        foreach (['loss' => SlaLossGraph::class, 'spread' => SlaSpreadGraph::class, 'jitter_rtt' => SlaJitterRttGraph::class] as $name => $class) {
            try {
                new $class($this->params("device_sla_$name"))->getDebugCommand();
                $this->fail("$name drew without data");
            } catch (NoGraphData) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_id_is_required_and_an_integer(): void
    {
        foreach (['', 'abc'] as $id) {
            try {
                new SlaLossGraph(new GraphParameters(['type' => 'device_sla_loss', 'device' => $this->device->device_id, 'id' => $id]))->getDebugCommand();
                $this->fail('accepted id ' . var_export($id, true));
            } catch (InvalidGraphInput) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidGraphInput::class);
        new SlaLossGraph(new GraphParameters(['type' => 'device_sla_loss', 'device' => $this->device->device_id]))->getDebugCommand();
    }

    public function test_an_sla_of_another_device_is_not_authorized(): void
    {
        $other = Device::factory()->create();
        $graph = new SlaSpreadGraph($this->params('device_sla_spread', ['device' => $other->device_id]));

        $this->assertFalse($graph->authorize());
        $this->expectException(UnauthorizedGraph::class);
        $graph->getDebugCommand();
    }

    public function test_an_unknown_sla_is_not_authorized_and_has_no_data(): void
    {
        $graph = new SlaJitterRttGraph($this->params('device_sla_jitter_rtt', ['id' => $this->sla->sla_id + 1000]));

        $this->assertFalse($graph->authorize());
        $this->expectException(NoGraphData::class);
        $graph->getSeries();
    }
}
