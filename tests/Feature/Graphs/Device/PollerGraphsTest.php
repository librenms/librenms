<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Device;

use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Graphs\Device\PollerModulesPerfGraph;
use App\Graphs\Device\PollerPerfGraph;
use App\Graphs\GraphFactory;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Tests\TestCase;

final class PollerGraphsTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('allow_unauth_graphs', true);
        LibrenmsConfig::set('poller_modules', ['ports' => true, 'core' => true, 'bgp-peers' => true, 'stp' => false, 'ospf' => false]);
        Rrd::partialMock()->shouldReceive('checkRrdExists')->andReturn(true);
        $this->device = Device::factory()->create(['hostname' => 'router.example.com', 'os' => 'linux']);
    }

    public function test_poller_time_shows_its_averages_and_percentiles(): void
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_poller_perf', 'device' => $this->device->device_id]));
        $this->assertInstanceOf(PollerPerfGraph::class, $graph);

        $command = $graph->getDebugCommand();

        $this->assertStringContainsString('DEF:ds0=router.example.com/poller-perf.rrd:poller:AVERAGE', (string) $command);
        $this->assertStringContainsString('DEF:ds0hourly=router.example.com/poller-perf.rrd:poller:AVERAGE:step=3600', (string) $command);
        $this->assertStringContainsString('VDEF:ds0p1=ds0,50,PERCENTNAN', (string) $command);
    }

    public function test_modules_enabled_for_the_device_are_stacked_by_name(): void
    {
        $this->device->setAttrib('poll_bgp-peers', 0);
        $this->device->setAttrib('poll_stp', 1);

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_poller_modules_perf', 'device' => $this->device->device_id]));
        $this->assertInstanceOf(PollerModulesPerfGraph::class, $graph);

        $series = $graph->getSeries();
        $this->assertSame(['core', 'ports', 'stp'], array_keys($series));
        $this->assertTrue($series['ports']->style->stacked);
        $this->assertStringContainsString('DEF:ds1=router.example.com/poller-perf-ports.rrd:poller:AVERAGE', (string) $graph->getDebugCommand());
    }
}
