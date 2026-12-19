<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphing;

use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Graphs\GraphAccess;
use App\Graphs\GraphFactory;
use App\Graphs\Legacy\LegacyGraph;
use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Graph;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;

final class LegacyGraphTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('allow_unauth_graphs', true);
    }

    public function test_auth_file_resolves_the_port_and_device(): void
    {
        $port = Port::factory()->for(Device::factory())->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'port_nupkts', 'id' => $port->port_id]));

        $this->assertInstanceOf(LegacyGraph::class, $graph);
        $this->assertTrue($graph->authorize());
        $this->assertEquals($port->port_id, $graph->getPageContext()->port?->port_id);
        $this->assertEquals($port->device_id, $graph->getPageContext()->device?->device_id);
    }

    public function test_guests_need_anonymous_graphs(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', false);
        $device = Device::factory()->create();

        $this->assertFalse($this->deviceGraph($device)->authorize());
        $this->assertTrue(app(GraphAccess::class)->trusted(fn (): bool => $this->deviceGraph($device)->authorize()));
    }

    public function test_users_need_permission_to_the_device(): void
    {
        $device = Device::factory()->create();
        $this->actingAs(User::factory()->create(['enabled' => 1]));

        $this->assertFalse($this->deviceGraph($device)->authorize());
    }

    public function test_alert_images_render_without_a_user(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', false);
        $device = Device::factory()->create();
        $backend = Mockery::mock(RrdBackendInterface::class);
        $backend->shouldReceive('graph')->once()->andReturn('image-data');
        $this->app->instance(RrdBackendInterface::class, $backend);

        $this->assertSame('image-data', Graph::getImage(['type' => 'device_ib_dns_performance', 'device' => $device->device_id, 'graph_type' => 'png'])->data);
        $this->assertFalse($this->deviceGraph($device)->authorize(), 'trust ends with the alert image');
    }

    public function test_graph_file_sets_title_and_options(): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_ib_dns_performance', 'id' => $device->device_id, 'title' => 'yes']));
        $this->assertInstanceOf(LegacyGraph::class, $graph);
        $options = $graph->getRrdCommandOptions();

        $this->assertContains('--vertical-label', $options);
        $this->assertContains('Answer time in milliseconds', $options);
        $this->assertContains('-l', $options);
        $this->assertContains('--title=' . $device->display, $options);
        $this->assertNotEmpty(preg_grep('/^DEF:PerfAA=/', $options));
    }

    public function test_user_title_replaces_the_graph_title(): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_ib_dns_performance', 'id' => $device->device_id, 'graph_title' => 'Custom']));

        $this->assertInstanceOf(LegacyGraph::class, $graph);
        $this->assertContains('--title=Custom', $graph->getRrdCommandOptions());
    }

    public function test_unexpected_errors_are_reported_without_showing_the_details(): void
    {
        Exceptions::fake();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'bill_bits']));

        try {
            $graph->authorize();
            $this->fail('Expected a graph error');
        } catch (GraphException $graphException) {
            $this->assertSame('Graph Error', $graphException->getMessage());
            $this->assertNotNull($graphException->getPrevious());
            Exceptions::assertReported($graphException->getPrevious()::class);
        }
    }

    public function test_title_is_available_before_the_rrd_options_are_built(): void
    {
        $device = Device::factory()->create();

        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_ib_dns_performance', 'id' => $device->device_id]));

        $this->assertSame($device->display, $graph->getTitle());
    }

    public function test_custom_oid_graph_shows_the_95th_percentile_of_known_samples(): void
    {
        $options = $this->customOidOptions();

        $this->assertContains('VDEF:oid_value_percentile=oid_value,95,PERCENTNAN', $options);
        $this->assertContains('LINE1:oid_value_percentile#aa0000', $options);
        $this->assertContains('GPRINT:oid_value_percentile:%6.2lf%s', $options);
        $this->assertStringContainsString('95th %', implode(' ', $options));
    }

    #[TestWith([0])]
    #[TestWith([99])]
    public function test_custom_oid_graph_uses_the_configured_percentile_for_both_periods(int $percentile): void
    {
        LibrenmsConfig::set('percentile_value', $percentile);

        $options = $this->customOidOptions(previous: true);

        $this->assertContains("VDEF:oid_value_percentile=oid_value,$percentile,PERCENTNAN", $options);
        $this->assertContains("VDEF:oid_value_percentileX=oid_valueX,$percentile,PERCENTNAN", $options);
    }

    public function test_custom_oid_graph_omits_disabled_percentiles(): void
    {
        LibrenmsConfig::set('graph_stat_percentile_disable', true);

        $this->assertStringNotContainsString('oid_value_percentile', implode(' ', $this->customOidOptions()));
    }

    public function test_custom_oid_percentile_is_opt_in_for_each_device_and_oid(): void
    {
        $device = Device::factory()->create();
        $device->customoids()->create(['customoid_descr' => 'traffic']);
        $device->customoids()->create(['customoid_descr' => 'another', 'customoid_show_percentile' => true]);
        Device::factory()->create()->customoids()->create(['customoid_descr' => 'traffic', 'customoid_show_percentile' => true]);

        $options = $this->customOidOptions(device: $device);

        $this->assertStringNotContainsString('oid_value_percentile', implode(' ', $options));
        $this->assertStringNotContainsString('95th %', implode(' ', $options));
    }

    public function test_multi_bits_aggregate_requires_two_series(): void
    {
        Rrd::partialMock()->shouldReceive('checkRrdExists')->andReturn(true);
        $customer = ['port_descr_type' => 'cust', 'port_descr_descr' => 'Example'];
        Port::factory()->for(Device::factory())->create($customer);
        $onePort = $this->aggregateOptions();
        Port::factory()->for(Device::factory())->create($customer);

        $this->assertEmpty($onePort);
        $this->assertNotEmpty($this->aggregateOptions());
        $this->assertEmpty($this->aggregateOptions(noagg: true));
    }

    /** @return array<int, string> */
    private function customOidOptions(bool $previous = false, ?Device $device = null): array
    {
        if (! $device instanceof Device) {
            $device = Device::factory()->create();
            $device->customoids()->create(['customoid_descr' => 'traffic', 'customoid_show_percentile' => true]);
        }

        $graph = (new GraphFactory)->graphFor(new GraphParameters([
            'type' => 'customoid_traffic',
            'device' => $device->device_id,
            'previous' => $previous ? 'yes' : 'no',
        ]));
        $this->assertInstanceOf(LegacyGraph::class, $graph);

        return $graph->getRrdCommandOptions();
    }

    private function deviceGraph(Device $device): LegacyGraph
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_ib_dns_performance', 'device' => $device->device_id]));
        $this->assertInstanceOf(LegacyGraph::class, $graph);

        return $graph;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function aggregateOptions(bool $noagg = false): array
    {
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'customer_bits', 'customer' => 'Example', 'noagg' => $noagg]));
        $this->assertInstanceOf(LegacyGraph::class, $graph);

        return preg_grep('/^CDEF:aggr/', array_map(strval(...), $graph->getRrdCommandOptions())) ?: [];
    }
}
