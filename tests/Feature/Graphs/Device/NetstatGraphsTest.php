<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Device;

use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Graphs\AbstractSeriesGraph;
use App\Graphs\Device\NetstatIcmpGraph;
use App\Graphs\Device\NetstatIcmpInfoGraph;
use App\Graphs\Device\NetstatIpForwardGraph;
use App\Graphs\Device\NetstatIpFragGraph;
use App\Graphs\Device\NetstatSnmpGraph;
use App\Graphs\Device\NetstatSnmpPktGraph;
use App\Graphs\Device\NetstatTcpGraph;
use App\Graphs\Device\NetstatUdpGraph;
use App\Graphs\GraphAccess;
use App\Graphs\GraphFactory;
use App\Graphs\Rrd\RrdFileResolver;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class NetstatGraphsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::shouldReceive('get')->byDefault()->andReturnUsing(fn ($key, $default = null) => $default);
        LibrenmsConfig::shouldReceive('get')->with('mono_font')->byDefault()->andReturn('DejaVuSansMono');
        LibrenmsConfig::shouldReceive('get')->with('display_sysname')->byDefault()->andReturn('hostname');
        LibrenmsConfig::shouldReceive('has')->byDefault()->andReturn(true);
    }

    /** @return array<string, array{string, class-string, string, list<string>}> */
    public static function graphProvider(): array
    {
        return [
            'icmp' => ['device_netstat_icmp', NetstatIcmpGraph::class, 'netstats-icmp',
                ['icmpInMsgs', 'icmpOutMsgs', 'icmpInErrors', 'icmpOutErrors', 'icmpInEchos', 'icmpOutEchos', 'icmpInEchoReps', 'icmpOutEchoReps']],
            'icmp_info' => ['device_netstat_icmp_info', NetstatIcmpInfoGraph::class, 'netstats-icmp',
                ['icmpInSrcQuenchs', 'icmpOutSrcQuenchs', 'icmpInRedirects', 'icmpOutRedirects', 'icmpInAddrMasks', 'icmpOutAddrMasks', 'icmpInAddrMaskReps', 'icmpOutAddrMaskReps']],
            'ip_forward' => ['device_netstat_ip_forward', NetstatIpForwardGraph::class, 'netstats-ip_forward',
                ['ipCidrRouteNumber']],
            'ip_frag' => ['device_netstat_ip_frag', NetstatIpFragGraph::class, 'netstats-ip',
                ['ipFragOKs', 'ipFragFails', 'ipReasmOKs', 'ipReasmFails', 'ipFragCreates', 'ipReasmReqds']],
            'snmp' => ['device_netstat_snmp', NetstatSnmpGraph::class, 'netstats-snmp',
                ['snmpInTraps', 'snmpOutTraps', 'snmpInTotalReqVars', 'snmpInTotalSetVars', 'snmpOutGetResponses', 'snmpOutSetRequests']],
            'snmp_pkt' => ['device_netstat_snmp_pkt', NetstatSnmpPktGraph::class, 'netstats-snmp',
                ['snmpInPkts', 'snmpOutPkts']],
            'tcp' => ['device_netstat_tcp', NetstatTcpGraph::class, 'netstats-tcp',
                ['tcpInSegs', 'tcpOutSegs', 'tcpActiveOpens', 'tcpPassiveOpens', 'tcpAttemptFails', 'tcpEstabResets', 'tcpRetransSegs']],
            'udp' => ['device_netstat_udp', NetstatUdpGraph::class, 'netstats-udp',
                ['udpInDatagrams', 'udpOutDatagrams', 'udpInErrors', 'udpNoPorts']],
        ];
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $fields
     */
    #[DataProvider('graphProvider')]
    public function test_it_resolves_the_graph_class(string $type, string $class, string $measurement, array $fields): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => $type, 'device' => $device->device_id]));

        $this->assertInstanceOf($class, $graph);
        $this->assertInstanceOf(AbstractSeriesGraph::class, $graph);

        $series = $graph->getSeries();
        $this->assertCount(count($fields), $series);
        foreach ($fields as $field) {
            $this->assertArrayHasKey($field, $series);
            $this->assertEquals($field, $series[$field]->field instanceof \App\Data\Graphing\Formula ? $series[$field]->field->tokens[0] : $series[$field]->field);
            $this->assertEquals($measurement, $series[$field]->metric->measurement);
        }
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $fields
     */
    #[DataProvider('graphProvider')]
    public function test_it_inverts_the_out_series(string $type, string $class, string $measurement, array $fields): void
    {
        $device = Device::factory()->create();
        $rrdFiles = Mockery::mock(RrdFileResolver::class);
        $rrdFiles->shouldReceive('pathFor')->andReturn('/rrd/netstats.rrd');
        $this->app->instance(RrdFileResolver::class, $rrdFiles);
        LibrenmsConfig::shouldReceive('get')->with(Mockery::pattern('/^graph_colours\./'))->andReturn('FF0000');

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => $type, 'device' => $device->device_id]));
        $command = app(GraphAccess::class)->trusted(fn (): ?string => $graph->getDebugCommand());

        // the legacy graphs inverted the series named Out, Retrans or Attempt, drawn below the axis
        foreach ($fields as $index => $field) {
            $inverted = (bool) preg_match('/Out|Retrans|Attempt/', $field);
            $this->assertSame($inverted, str_contains($command, "CDEF:ds$index" . 'drawn' . "=ds$index,-1,*"), "$type series $field");
        }
        $this->assertStringContainsString('LINE1.25:', (string) $command);
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $fields
     */
    #[DataProvider('graphProvider')]
    public function test_it_draws_with_the_rrd_backend(string $type, string $class, string $measurement, array $fields): void
    {
        $device = Device::factory()->create();
        $rrdFiles = Mockery::mock(RrdFileResolver::class);
        $rrdFiles->shouldReceive('pathFor')->andReturn("localhost/$measurement.rrd");
        $this->app->instance(RrdFileResolver::class, $rrdFiles);
        LibrenmsConfig::shouldReceive('get')->with(Mockery::pattern('/^graph_colours\./'))->andReturn('FF0000');
        session(['preferences.timezone' => 'Pacific/Auckland']);

        $backend = Mockery::mock(RrdBackendInterface::class);
        $backend->shouldReceive('graph')
            ->once()
            ->with(Mockery::on(fn (array $options): true => true), 'Pacific/Auckland')
            ->andReturn('image-data');
        $this->app->instance(RrdBackendInterface::class, $backend);

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => $type, 'device' => $device->device_id]));

        $this->assertSame('image-data', app(GraphAccess::class)->trusted(fn (): \App\Data\Graphing\GraphImage => $graph->render())->data);
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $fields
     */
    #[DataProvider('graphProvider')]
    public function test_it_authorizes_based_on_device(string $type, string $class, string $measurement, array $fields): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => $type, 'device' => $device->device_id]));

        $this->actingAs(User::factory()->create());

        \Illuminate\Support\Facades\Gate::shouldReceive('allows')
            ->with('view', Mockery::on(fn ($d): bool => $d instanceof Device && $d->device_id === $device->device_id))
            ->once()
            ->andReturn(true);

        $this->assertTrue($graph->authorize());
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $fields
     */
    #[DataProvider('graphProvider')]
    public function test_it_allows_trusted_guests(string $type, string $class, string $measurement, array $fields): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => $type, 'device' => $device->device_id]));

        \Illuminate\Support\Facades\Gate::shouldReceive('allows')->never();

        $this->assertTrue(app(GraphAccess::class)->trusted(fn (): bool => $graph->authorize()));
    }
}
