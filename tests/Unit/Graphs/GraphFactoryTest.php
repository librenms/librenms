<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Graphs;

use App\Data\Graphing\GraphParameters;
use App\Data\Graphing\GraphPageContext;
use App\Data\Graphing\Legacy\LegacyAuthResult;
use App\Graphs\Bill\HistoricbitsGraph;
use App\Graphs\Device\NetstatIpGraph;
use App\Graphs\Device\SlaJitterRttGraph;
use App\Graphs\Device\SlaLossGraph;
use App\Graphs\Device\SlaSpreadGraph;
use App\Graphs\GraphFactory;
use App\Graphs\Legacy\LegacyGraph;
use App\Graphs\Legacy\LegacyGraphScript;
use LibreNMS\Exceptions\InvalidGraph;
use LibreNMS\Tests\TestCase;

final class GraphFactoryTest extends TestCase
{
    public function test_it_resolves_graph_classes(): void
    {
        $factory = new GraphFactory;

        $this->assertInstanceOf(NetstatIpGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_netstat_ip'])));
        $this->assertInstanceOf(HistoricbitsGraph::class, $factory->graphFor(new GraphParameters(['type' => 'bill_historicbits'])));
        $this->assertInstanceOf(SlaLossGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_sla_loss'])));
        $this->assertInstanceOf(SlaSpreadGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_sla_spread'])));
        $this->assertInstanceOf(SlaJitterRttGraph::class, $factory->graphFor(new GraphParameters(['type' => 'device_sla_jitter_rtt'])));
    }

    public function test_it_falls_back_to_legacy_graphs(): void
    {
        $this->assertInstanceOf(LegacyGraph::class, (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_ucd_load'])));
    }

    public function test_legacy_graphs_resolve_the_global_rrd_facade_alias(): void
    {
        $script = LegacyGraphScript::find('application', 'mysql_query_cache');
        $this->assertNotNull($script);

        $auth = new LegacyAuthResult(true, new GraphPageContext, [
            'device' => ['hostname' => 'example'],
            'app' => (object) ['app_id' => 7],
        ]);
        $result = $script->runGraph($auth, new GraphParameters(['type' => 'application_mysql_query_cache']));

        $this->assertSame('example/app-mysql-7.rrd', $result->rrdFiles[0]->relativePath());
        $this->assertStringContainsString('Commands', $result->rrdOptions[0]);
    }

    public function test_it_rejects_unknown_graphs(): void
    {
        $this->expectException(InvalidGraph::class);

        (new GraphFactory)->graphFor(new GraphParameters(['type' => 'device_doesnotexist']));
    }

    public function test_it_does_not_resolve_abstract_graph_classes(): void
    {
        $this->expectException(InvalidGraph::class);

        (new GraphFactory)->graphFor(new GraphParameters(['type' => 'bill_bill']));
    }

    public function test_subtypes_may_contain_spaces(): void
    {
        $this->assertInstanceOf(LegacyGraph::class, (new GraphFactory)->graphFor(new GraphParameters(['type' => 'customoid_Test OID'])));
    }

    public function test_only_plain_subtypes_resolve_to_classes(): void
    {
        $factory = new GraphFactory;

        foreach (['device_netstat ip', 'device_Netstat_Ip', 'device_netstat-ip', 'device_netstat.ip'] as $type) {
            try {
                $this->assertNotInstanceOf(NetstatIpGraph::class, $factory->graphFor(new GraphParameters(['type' => $type])), $type);
            } catch (InvalidGraph) {
                $this->addToAssertionCount(1); // not a graph at all is fine too
            }
        }
    }

    public function test_auth_files_and_paths_are_not_graphs(): void
    {
        foreach (['device_auth', 'device_..', 'device_../port/bits', 'customoid_..'] as $type) {
            try {
                (new GraphFactory)->graphFor(new GraphParameters(['type' => $type]));
                $this->fail("$type should not be a graph");
            } catch (InvalidGraph) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_it_lists_subtypes_from_classes_and_legacy_files(): void
    {
        $factory = new GraphFactory;

        $device = $factory->subtypes('device');
        $this->assertContains('processor', $device);
        $this->assertContains('netstat_ip', $device);
        $this->assertContains('ucd_load', $device);
        $this->assertNotContains('auth', $device);

        $bill = $factory->subtypes('bill');
        $this->assertContains('historicbits', $bill);
        $this->assertContains('bits', $bill);
        $this->assertNotContains('bill', $bill);
    }

    public function test_framework_classes_are_not_graph_types(): void
    {
        $factory = new GraphFactory;

        foreach (['legacy_legacy', 'Legacy_legacy', 'LEGACY_legacy', 'rrd_graph', 'rrd_renderer'] as $type) {
            try {
                $factory->graphFor(new GraphParameters(['type' => $type]));
                $this->fail("$type should not be a graph");
            } catch (InvalidGraph) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $factory->subtypes('legacy'));
        $this->assertSame([], $factory->subtypes('rrd'));
    }
}
