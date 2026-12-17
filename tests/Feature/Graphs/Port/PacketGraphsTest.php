<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Port;

use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Graphs\GraphFactory;
use App\Graphs\Port\ErrorsGraph;
use App\Graphs\Port\UpktsGraph;
use App\Graphs\Rrd\RrdFileResolver;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Tests\TestCase;

final class PacketGraphsTest extends TestCase
{
    use RefreshDatabase;

    private Port $port;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('allow_unauth_graphs', true);
        LibrenmsConfig::set('graphs.split_axis', true);
        $this->port = Port::factory()->for(Device::factory())->create();
        $this->mock(RrdFileResolver::class)->shouldReceive('pathFor')->andReturn('host/port-id1.rrd');
    }

    public function test_unicast_packets_draw_out_below_the_axis(): void
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'port_upkts', 'id' => $this->port->port_id]));
        $this->assertInstanceOf(UpktsGraph::class, $graph);

        $command = $graph->getDebugCommand();

        $this->assertStringContainsString('DEF:ds0=host/port-id1.rrd:INUCASTPKTS:AVERAGE', (string) $command);
        $this->assertStringContainsString('DEF:ds1=host/port-id1.rrd:OUTUCASTPKTS:AVERAGE', (string) $command);
        $this->assertStringContainsString('AREA:ds1maxdrawn#FFEFAA', (string) $command);
        $this->assertStringContainsString('GPRINT:ds1:LAST: %7.2lf%spps\g', (string) $command);
    }

    public function test_inverse_swaps_directions(): void
    {
        $series = new UpktsGraph(new GraphParameters(['type' => 'port_upkts', 'id' => $this->port->port_id, 'inverse' => true]))->getSeries();

        $this->assertSame('OUTUCASTPKTS', $series['in']->field);
        $this->assertSame('INUCASTPKTS', $series['out']->field);
    }

    public function test_errors_and_discards_stack_in_each_direction(): void
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'port_errors', 'id' => $this->port->port_id]));
        $this->assertInstanceOf(ErrorsGraph::class, $graph);

        $command = $graph->getDebugCommand();

        $this->assertStringContainsString("'AREA:ds0#FF3300:Errors In        '", (string) $command);
        $this->assertStringContainsString("'AREA:ds1#805080:Discards In      :STACK'", (string) $command);
        $this->assertStringContainsString("'AREA:ds2drawn#FF6633:Errors Out       '", (string) $command);
        $this->assertStringContainsString("'AREA:ds3drawn#C0A060:Discards Out     :STACK'", (string) $command);
    }

    public function test_stacked_graphs_draw_everything_above_the_axis(): void
    {
        LibrenmsConfig::set('graphs.split_axis', false);

        $command = new ErrorsGraph(new GraphParameters(['type' => 'port_errors', 'id' => $this->port->port_id]))->getDebugCommand();

        // out overlays in, stacked separately so it is not drawn on top of in
        $this->assertStringNotContainsString('drawn', (string) $command);
        $this->assertStringContainsString("'AREA:ds2#FF663388:Errors Out       '", (string) $command);
        $this->assertStringContainsString("'AREA:ds3#C0A06088:Discards Out     :STACK'", (string) $command);
    }
}
