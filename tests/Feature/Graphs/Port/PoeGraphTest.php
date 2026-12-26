<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Port;

use App\Data\Graphing\GraphParameters;
use App\Data\Graphing\SeriesRole;
use App\Facades\LibrenmsConfig;
use App\Graphs\GraphFactory;
use App\Graphs\Port\PoeGraph;
use App\Graphs\Rrd\RrdFileResolver;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Tests\TestCase;

final class PoeGraphTest extends TestCase
{
    use RefreshDatabase;

    private Port $port;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $device = Device::factory()->create(['hostname' => 'switch.example.com']);
        $this->port = Port::factory()->for($device)->create(['ifDescr' => 'GigabitEthernet1/0/3']);
    }

    private function graph(): PoeGraph
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'port_poe', 'id' => $this->port->port_id]));
        $this->assertInstanceOf(PoeGraph::class, $graph);

        return $graph;
    }

    public function test_draw_and_budget_are_drawn_in_watts(): void
    {
        $series = $this->graph()->getSeries();

        $this->assertSame(['consumption', 'peak', 'allocated', 'available'], array_keys($series));
        $this->assertSame('PortConsumption', $series['consumption']->field);
        $this->assertSame('PortMaxPwrDrawn', $series['peak']->field);
        $this->assertSame('PortPwrAllocated', $series['allocated']->field);
        $this->assertSame('PortPwrAvailable', $series['available']->field);
        foreach ($series as $data) {
            $this->assertSame('W', $data->unit);
            $this->assertSame(0.001, $data->scale);
        }
        $this->assertSame(SeriesRole::Used, $series['consumption']->style->role);
        $this->assertTrue($series['consumption']->style->fill);
        $this->assertSame(SeriesRole::Total, $series['available']->style->role);
    }

    public function test_it_reads_the_file_the_poller_writes(): void
    {
        $metric = $this->port->load('device')->metricIdentity('port_poe');

        $this->assertContains('switch.example.com/' . RrdNaming::portName($this->port->port_id, 'poe') . '.rrd', array_map(fn (\LibreNMS\RRD\RrdPath $path): string => $path->relativePath(), RrdNaming::metricNames($metric)));
    }

    public function test_the_command_scales_milliwatts_to_watts(): void
    {
        $file = 'switch.example.com/' . RrdNaming::portName($this->port->port_id, 'poe') . '.rrd';
        $this->mock(RrdFileResolver::class)->shouldReceive('pathFor')->andReturn($file);

        $command = $this->graph()->getDebugCommand();

        $this->assertStringContainsString("DEF:ds0raw=$file:PortConsumption:AVERAGE", $command);
        $this->assertStringContainsString('CDEF:ds0=ds0raw,0.001,*', $command);
    }

    public function test_it_is_listed_with_the_port_graphs(): void
    {
        $this->assertContains('poe', (new GraphFactory)->subtypes('port'));
    }
}
