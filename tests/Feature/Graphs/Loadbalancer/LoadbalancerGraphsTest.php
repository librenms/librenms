<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Loadbalancer;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphParameters;
use App\Data\Graphing\SeriesSum;
use App\Facades\Rrd;
use App\Graphs\Device\LoadbalancerBitsGraph;
use App\Graphs\Device\LoadbalancerConnsGraph;
use App\Graphs\Device\LoadbalancerCurrconnsGraph;
use App\Graphs\Device\LoadbalancerDroppedBitsGraph;
use App\Graphs\Device\LoadbalancerDroppedGraph;
use App\Graphs\Device\LoadbalancerPktsGraph;
use App\Graphs\Device\LoadbalancerRequestsGraph;
use App\Graphs\Device\LoadbalancerResolvedGraph;
use App\Graphs\GraphAccess;
use App\Graphs\GraphFactory;
use App\Graphs\Loadbalancer\BitsGraph;
use App\Graphs\Loadbalancer\ConnsGraph;
use App\Graphs\Loadbalancer\CurrconnsGraph;
use App\Graphs\Loadbalancer\DroppedBitsGraph;
use App\Graphs\Loadbalancer\PktsGraph;
use App\Graphs\Loadbalancer\RequestsGraph;
use App\Models\Device;
use App\Models\Loadbalancer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Exceptions\InvalidGraphInput;
use LibreNMS\Exceptions\NoGraphData;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\TestCase;
use Mockery;

final class LoadbalancerGraphsTest extends TestCase
{
    use RefreshDatabase;

    public function testGraphTypesResolveToGenericClasses(): void
    {
        $factory = app(GraphFactory::class);

        $this->assertInstanceOf(BitsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => 1])));
        $this->assertInstanceOf(DroppedBitsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_dropped_bits', 'id' => 1])));
        $this->assertInstanceOf(PktsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_pkts', 'id' => 1])));
        $this->assertInstanceOf(ConnsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_conns', 'id' => 1])));
        $this->assertInstanceOf(CurrconnsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_currconns', 'id' => 1])));
        $this->assertInstanceOf(RequestsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'loadbalancer_requests', 'id' => 1])));

        $this->assertInstanceOf(LoadbalancerBitsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_bits', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerDroppedBitsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_dropped_bits', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerPktsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_pkts', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerConnsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_conns', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerCurrconnsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_currconns', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerRequestsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_requests', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerResolvedGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_resolved', 'device' => 1])));
        $this->assertInstanceOf(LoadbalancerDroppedGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_loadbalancer_dropped', 'device' => 1])));

        $this->assertEqualsCanonicalizing(
            ['bits', 'conns', 'currconns', 'dropped_bits', 'pkts', 'requests'],
            $factory->subtypes('loadbalancer'),
        );
    }

    public function testItemGraphsBuildSeriesByLoadBalancerType(): void
    {
        $device = Device::factory()->create(['os' => 'f5', 'hostname' => 'f5.example.com']);
        $vs = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::VirtualServer, 'name' => '/Common/vs1', 'lb_index' => '1.1']);
        $bwc = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::BandwidthController, 'name' => '/Common/bwc1', 'lb_index' => '2.1']);
        $wide = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::WideIp, 'name' => 'app.example.com', 'lb_index' => '3.1']);
        $gslbPool = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::GslbPool, 'name' => 'pool-app', 'lb_index' => '4.1']);

        $vsBits = new BitsGraph(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => $vs->id]))->getSeries();
        $this->assertSame(['in', 'out'], array_keys($vsBits));
        $this->assertSame(8.0, $vsBits['in']->scale);
        $this->assertFalse($vsBits['in']->style->invert);
        $this->assertTrue($vsBits['out']->style->invert);

        $bwcBits = new BitsGraph(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => $bwc->id]))->getSeries();
        $this->assertSame(['in'], array_keys($bwcBits));

        $bwcDropped = new DroppedBitsGraph(new GraphParameters(['type' => 'loadbalancer_dropped_bits', 'id' => $bwc->id]))->getSeries();
        $this->assertSame(['dropped'], array_keys($bwcDropped));
        $this->assertSame('bytesdropped', $bwcDropped['dropped']->field);
        $this->assertSame(8.0, $bwcDropped['dropped']->scale);

        $bwcPkts = new PktsGraph(new GraphParameters(['type' => 'loadbalancer_pkts', 'id' => $bwc->id]))->getSeries();
        $this->assertSame(['in'], array_keys($bwcPkts));

        $wideReqs = new RequestsGraph(new GraphParameters(['type' => 'loadbalancer_requests', 'id' => $wide->id]))->getSeries();
        $this->assertSame(['requests', 'resolved', 'dropped'], array_keys($wideReqs));

        $poolReqs = new RequestsGraph(new GraphParameters(['type' => 'loadbalancer_requests', 'id' => $gslbPool->id]))->getSeries();
        $this->assertSame(['resolved', 'dropped'], array_keys($poolReqs));
    }

    public function testPoolItemGraphsAggregateEnabledMembersOfThatPool(): void
    {
        $device = Device::factory()->create(['os' => 'acos', 'hostname' => 'acos.example.com']);
        $pool = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::Pool, 'name' => 'sg-web']);
        $m1 = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::PoolMember, 'name' => 'web1', 'port' => 80, 'pool' => 'sg-web']);
        $m2 = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::PoolMember, 'name' => 'web2', 'port' => 80, 'pool' => 'sg-web']);
        Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::PoolMember, 'name' => 'disabled', 'port' => 80, 'pool' => 'sg-web', 'disabled' => true]);
        Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::PoolMember, 'name' => 'other', 'port' => 80, 'pool' => 'sg-other']);

        $bits = new BitsGraph(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => $pool->id]))->getSeries();
        $this->assertSame(["in_$m1->id", "out_$m1->id", "in_$m2->id", "out_$m2->id", 'in', 'out', 'aggregate'], array_keys($bits));
        $this->assertSame('web1:80 In', $bits["in_$m1->id"]->description);
        $this->assertInstanceOf(SeriesSum::class, $bits['in']);
        $this->assertSame(["in_$m1->id", "in_$m2->id"], $bits['in']->series);

        $currconns = new CurrconnsGraph(new GraphParameters(['type' => 'loadbalancer_currconns', 'id' => $pool->id]))->getSeries();
        $this->assertSame(["lb_$m1->id", "lb_$m2->id", 'total'], array_keys($currconns));
        $this->assertSame('curconns', $currconns["lb_$m1->id"]->field);
    }

    public function testDeviceAggregateGraphFiltersByLbTypeAndCollapsesLargeSets(): void
    {
        $device = Device::factory()->create(['os' => 'acos', 'hostname' => 'acos.example.com']);
        Loadbalancer::factory()->for($device)->count(21)->sequence(
            fn ($seq): array => ['type' => LoadBalancerType::VirtualServer, 'name' => "vs-$seq->index", 'lb_index' => "1.$seq->index"],
        )->create();
        $vport = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::VirtualService, 'name' => 'vs-0:443', 'lb_index' => '2.0']);

        $collapsed = new LoadbalancerCurrconnsGraph(new GraphParameters([
            'type' => 'device_loadbalancer_currconns',
            'device' => $device->device_id,
            'lb_type' => 'virtual_server',
        ]))->getSeries();

        $this->assertCount(22, $collapsed); // 21 hidden series + 1 drawn total sum
        $this->assertInstanceOf(SeriesSum::class, $collapsed['total']);
        $this->assertFalse($collapsed['total']->style->legendOnly);
        $this->assertTrue($collapsed['total']->style->fill);
        foreach ($collapsed as $key => $series) {
            if ($series instanceof DataSeries) {
                $this->assertTrue($series->style->hidden, "$key should be hidden when collapsing >20 items");
            }
        }

        $vportSeries = new LoadbalancerCurrconnsGraph(new GraphParameters([
            'type' => 'device_loadbalancer_currconns',
            'device' => $device->device_id,
            'lb_type' => 'virtual_service',
        ]))->getSeries();
        $this->assertSame(["lb_$vport->id"], array_keys($vportSeries));
        $this->assertFalse($vportSeries["lb_$vport->id"]->style->hidden);
    }

    public function testCurrconnsDebugCommandResolvesLegacyF5AndAcosRrdFilesAndDatasets(): void
    {
        $f5 = Device::factory()->create(['os' => 'f5', 'hostname' => 'f5.example.com']);
        $f5Vs = Loadbalancer::factory()->for($f5)->create([
            'type' => LoadBalancerType::VirtualServer,
            'name' => 'vs-web',
            'lb_index' => '1.65',
        ]);
        $f5File = 'f5.example.com/f5-ltm-vs-vs-web-' . $f5Vs->hash() . '-currconns.rrd';

        $acos = Device::factory()->create(['os' => 'acos', 'hostname' => 'acos.example.com']);
        $acosVs = Loadbalancer::factory()->for($acos)->create([
            'type' => LoadBalancerType::VirtualServer,
            'name' => 'vs-api',
            'lb_index' => '2.1',
        ]);
        $acosFile = 'acos.example.com/acos-slb-vs-vs-api-' . $acosVs->hash() . '.rrd';

        Rrd::partialMock();
        Rrd::shouldReceive('checkRrdExists')->andReturnUsing(
            fn (RrdPath $path): bool => in_array($path->relativePath(), [$f5File, $acosFile], true),
        );

        $f5Command = app(GraphAccess::class)->trusted(
            fn (): ?string => new CurrconnsGraph(new GraphParameters(['type' => 'loadbalancer_currconns', 'id' => $f5Vs->id]))->getDebugCommand(),
        );
        $this->assertStringContainsString("DEF:ds0=$f5File:currconns:AVERAGE", (string) $f5Command);

        $acosCommand = app(GraphAccess::class)->trusted(
            fn (): ?string => new CurrconnsGraph(new GraphParameters(['type' => 'loadbalancer_currconns', 'id' => $acosVs->id]))->getDebugCommand(),
        );
        $this->assertStringContainsString("DEF:ds0=$acosFile:curconns:AVERAGE", (string) $acosCommand);
    }

    public function testTitlePageContextValidationAndAuthorization(): void
    {
        $device = Device::factory()->create(['os' => 'f5', 'hostname' => 'f5.example.com']);
        $vs = Loadbalancer::factory()->for($device)->create(['type' => LoadBalancerType::VirtualServer, 'name' => '/Common/web']);

        $graph = new BitsGraph(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => $vs->id]));
        $this->assertSame($device->shortDisplayName() . '::/Common/web', $graph->getTitle());
        $this->assertSame($device->device_id, $graph->getPageContext()->device?->device_id);
        $this->assertSame(' :: Virtual Server :: /Common/web', $graph->getPageContext()->subtitle);

        $this->actingAs(User::factory()->create());
        Gate::shouldReceive('allows')
            ->with('view', Mockery::on(fn ($model): bool => $model instanceof Loadbalancer && $model->id === $vs->id))
            ->once()
            ->andReturn(false);
        $this->assertFalse($graph->authorize());

        $missing = new BitsGraph(new GraphParameters(['type' => 'loadbalancer_bits', 'id' => 999999]));
        $this->assertFalse(app(GraphAccess::class)->trusted(fn (): bool => $missing->authorize()));
        $this->expectException(NoGraphData::class);
        $missing->getSeries();
    }

    public function testInvalidLbTypeFailsValidation(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $graph = new LoadbalancerBitsGraph(new GraphParameters([
            'type' => 'device_loadbalancer_bits',
            'device' => $device->device_id,
            'lb_type' => 'not_a_type',
        ]));

        $this->expectException(InvalidGraphInput::class);
        app(GraphAccess::class)->trusted(fn (): ?string => $graph->getDebugCommand());
    }
}
