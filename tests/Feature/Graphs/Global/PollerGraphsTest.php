<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Graphs\Global;

use App\Data\Graphing\GraphParameters;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Graphs\Global\PollerModulesPerfGraph;
use App\Graphs\Global\PollerPerfGraph;
use App\Graphs\GraphFactory;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Exceptions\InvalidGraphInput;
use LibreNMS\Interfaces\Data\Graphing\GraphInterface;
use LibreNMS\RRD\RrdPath;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class PollerGraphsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('poller_modules', ['ports' => true, 'core' => true, 'stp' => true]);
        // c has not been polled yet, no device polled stp
        Rrd::partialMock()->shouldReceive('checkRrdExists')
            ->andReturnUsing(fn (RrdPath $path): bool => (bool) preg_match('#^[ab]\.example\.com/poller-perf(-ports|-core)?\.rrd$#', $path->relativePath()));
        foreach (['a', 'b', 'c'] as $name) {
            Device::factory()->create(['hostname' => "$name.example.com"]);
        }
    }

    private function graph(string $type): GraphInterface
    {
        return (new GraphFactory)->graphFor(new GraphParameters(['type' => $type]));
    }

    public function test_it_draws_the_total_and_average_poller_time_of_polled_devices(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $graph = $this->graph('global_poller_perf');
        $this->assertInstanceOf(PollerPerfGraph::class, $graph);

        $command = (string) $graph->getDebugCommand();

        $this->assertStringContainsString('DEF:ds0=a.example.com/poller-perf.rrd:poller:AVERAGE', $command);
        $this->assertStringContainsString('DEF:ds1=b.example.com/poller-perf.rrd:poller:AVERAGE', $command);
        $this->assertStringContainsString('CDEF:ds2=ds0,ds1,ADDNAN', $command);
        $this->assertStringContainsString('CDEF:ds3=ds0,ds1,2,AVG', $command);
        $this->assertStringNotContainsString('c.example.com', $command);
    }

    public function test_it_draws_only_the_requested_module(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $graph = (new GraphFactory)->graphFor(new GraphParameters(['type' => 'global_poller_perf', 'module' => 'ports']));

        $command = (string) $graph->getDebugCommand();

        $this->assertStringContainsString('DEF:ds0=a.example.com/poller-perf-ports.rrd:poller:AVERAGE', $command);
        $this->assertStringNotContainsString('poller-perf.rrd', $command);
        $this->assertSame('Poller Time :: ports', $graph->getTitle());
    }

    public function test_it_rejects_unknown_modules(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', true);

        $this->expectException(InvalidGraphInput::class);

        (new GraphFactory)->graphFor(new GraphParameters(['type' => 'global_poller_perf', 'module' => 'nope']))->getDebugCommand();
    }

    public function test_the_performance_page_draws_all_modules_only_on_request(): void
    {
        $user = User::factory()->admin()->create(['enabled' => 1]);

        $this->actingAs($user)->get(route('poller.performance'))
            ->assertOk()
            ->assertSee('module=ports', false)
            ->assertDontSee('global_poller_modules_perf');

        $this->get(route('poller.performance', ['module' => 'all', 'period' => 'week']))
            ->assertOk()
            ->assertSee('type=global_poller_modules_perf', false)
            ->assertDontSee('module=ports', false);
    }

    public function test_it_stacks_the_time_of_each_module_on_all_devices(): void
    {
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $graph = $this->graph('global_poller_modules_perf');
        $this->assertInstanceOf(PollerModulesPerfGraph::class, $graph);

        $command = (string) $graph->getDebugCommand();

        $this->assertStringContainsString('DEF:ds0=a.example.com/poller-perf-core.rrd:poller:AVERAGE', $command);
        $this->assertMatchesRegularExpression('/AREA:ds2#\w+:core .*AREA:ds5#\w+:ports +:STACK/', $command);
        $this->assertStringNotContainsString('stp', $command, 'modules without data are left out');
    }

    public function test_only_users_who_can_view_all_devices_are_authorized(): void
    {
        Role::findOrCreate('admin');
        $this->assertFalse($this->graph('global_poller_perf')->authorize(), 'guest');

        $user = User::factory()->create(['enabled' => 1]);
        $user->devicesOwned()->attach(Device::first());
        $this->actingAs($user);
        $this->assertFalse($this->graph('global_poller_perf')->authorize(), 'user of one device');

        $this->actingAs(User::factory()->create(['enabled' => 1])->assignRole('admin'));
        $this->assertTrue($this->graph('global_poller_perf')->authorize(), 'admin');
    }
}
