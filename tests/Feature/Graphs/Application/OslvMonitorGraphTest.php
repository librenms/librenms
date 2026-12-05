<?php

namespace LibreNMS\Tests\Feature\Graphs\Application;

use App\Data\Graphing\GraphParameters;
use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Graphs\Application\OslvMonitorGraph;
use App\Graphs\GraphFactory;
use App\Graphs\Rrd\RrdFileResolver;
use App\Models\Application;
use App\Models\Device;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Tests\TestCase;

final class OslvMonitorGraphTest extends TestCase
{
    use RefreshDatabase;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        LibrenmsConfig::set('allow_unauth_graphs', true);
        $device = Device::factory()->create(['hostname' => 'oslv.example.com']);
        $this->application = Application::factory()->for($device)->create(['app_type' => 'oslv_monitor']);
    }

    public function testEveryGraphHasItsStatsAndUnit(): void
    {
        foreach (OslvMonitorGraph::subtypes() as $subtype) {
            $graph = new OslvMonitorGraph($this->params("application_$subtype"));

            $this->assertNotEmpty($graph->getSeries(), $subtype);
            $this->assertStringNotContainsString('graph.application', $this->command("application_$subtype"), "$subtype has a translation missing");
        }
    }

    public function testTotalsReadTheFileOfEachStat(): void
    {
        $command = $this->command('application_oslv_monitor_faults');

        $this->assertStringContainsString("DEF:ds0=oslv.example.com/app-oslv_monitor-{$this->application->app_id}-totals_minor-faults.rrd:data:AVERAGE", $command);
        $this->assertStringContainsString("DEF:ds1=oslv.example.com/app-oslv_monitor-{$this->application->app_id}-totals_major-faults.rrd:data:AVERAGE", $command);
        $this->assertStringContainsString('faults/sec', $command);
    }

    public function testAnOslvmReadsItsOwnFiles(): void
    {
        $graph = new OslvMonitorGraph($this->params('application_oslv_monitor_rss', ['oslvm' => 'www1']));

        $this->assertSame(['oslvm' => 'www1'], array_slice($graph->getSeries()['rss']->metric->tags, 3));
        $this->assertStringEndsWith('::www1', $graph->getTitle());
        $this->assertStringContainsString("oslv.example.com/app-oslv_monitor-{$this->application->app_id}-oslvm___www1___rss.rrd:data", $this->command('application_oslv_monitor_rss', ['oslvm' => 'www1']));
    }

    public function testStatsWithoutAFileAreLeftOut(): void
    {
        // a backend reports either bytes or blocks
        $command = $this->command('application_oslv_monitor_rwd_amount', exists: fn (string $file) => ! str_contains($file, 'blocks'));

        $this->assertStringContainsString('totals_rbytes.rrd', $command);
        $this->assertStringNotContainsString('blocks.rrd', $command);
    }

    public function testRwdAmountIsInBytesForCgroups(): void
    {
        $this->assertStringContainsString('blocks/sec', $this->command('application_oslv_monitor_rwd_amount'));

        $this->application->data = ['backend' => 'cgroups'];
        $this->application->save();

        $this->assertStringContainsString('bytes/sec', $this->command('application_oslv_monitor_rwd_amount'));
    }

    /**
     * The rrdtool command of the graph, the file of each stat existing unless $exists says otherwise
     *
     * @param  array<string, mixed>  $vars  extra graph parameters, such as oslvm
     * @param  Closure(string): bool|null  $exists  given the file of a stat, whether it exists
     */
    private function command(string $type, array $vars = [], ?Closure $exists = null): string
    {
        $prefix = "oslv.example.com/app-oslv_monitor-{$this->application->app_id}-";
        $this->mock(RrdFileResolver::class)->shouldReceive('pathFor')->andReturnUsing(function (MetricIdentity $metric, string $field) use ($prefix, $exists) {
            $file = $prefix . (isset($metric->tags['oslvm']) ? "oslvm___{$metric->tags['oslvm']}___$field" : "totals_$field") . '.rrd';

            return $exists === null || $exists($file) ? $file : null;
        });

        return (string) app(GraphFactory::class)->graphFor($this->params($type, ['from' => 1000000, 'to' => 1003600, ...$vars]))->getDebugCommand();
    }

    /**
     * @param  array<string, mixed>  $vars  extra graph parameters
     */
    private function params(string $type, array $vars = []): GraphParameters
    {
        return new GraphParameters(['type' => $type, 'id' => $this->application->app_id, ...$vars]);
    }
}
