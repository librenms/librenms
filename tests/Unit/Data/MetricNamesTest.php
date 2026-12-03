<?php

namespace LibreNMS\Tests\Unit\Data;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('datastores')]
final class MetricNamesTest extends TestCase
{
    private function processor(): MetricIdentity
    {
        return new MetricIdentity('processor', ['hostname' => 'localhost', 'type' => 'hr', 'index' => 1]);
    }

    public function testACleanedUpMetricIsStoredUnderTheNamesItHad(): void
    {
        $legacy = new MetricNames()->storedAs($this->processor());

        $this->assertNotNull($legacy);
        $this->assertSame('processors', $legacy->measurement);
        $this->assertSame(['processor_type' => 'hr', 'processor_index' => 1], $legacy->tagsOf($this->processor()));
        $this->assertSame(['processor', 'hr', '1'], $legacy->rrdNameOf($this->processor()));
    }

    public function testMempoolsAndSensorsKeepTheTagsTheyWereStoredWith(): void
    {
        $mempool = new MetricIdentity('mempool', ['hostname' => 'localhost', 'type' => 'hrstorage', 'class' => 'system', 'index' => 1]);
        $legacy = new MetricNames()->storedAs($mempool);
        $this->assertSame(['mempool_type' => 'hrstorage', 'mempool_class' => 'system', 'mempool_index' => 1], $legacy?->tagsOf($mempool));
        $this->assertSame(['mempool', 'hrstorage', 'system', '1'], $legacy->rrdNameOf($mempool));

        $sensor = new MetricIdentity('sensor', ['hostname' => 'localhost', 'class' => 'voltage', 'type' => 'rfc', 'index' => '7']);
        $legacy = new MetricNames()->storedAs($sensor);
        $this->assertSame(['sensor_class' => 'voltage', 'sensor_type' => 'rfc', 'sensor_index' => '7'], $legacy?->tagsOf($sensor));
        $this->assertSame(['sensor', 'voltage', 'rfc', '7'], $legacy->rrdNameOf($sensor));

        $ipmi = new MetricIdentity('sensor', ['hostname' => 'localhost', 'class' => 'voltage', 'type' => 'ipmi', 'descr' => 'PSU 1']);
        $legacy = new MetricNames()->storedAs($ipmi);
        $this->assertSame('ipmi', $legacy?->measurement);
        $this->assertSame(['sensor_class' => 'voltage', 'sensor_type' => 'ipmi', 'sensor_descr' => 'PSU 1'], $legacy->tagsOf($ipmi));
        $this->assertSame(['sensor', 'voltage', 'ipmi', 'PSU 1'], $legacy->rrdNameOf($ipmi));

        $vp = new MetricIdentity('atm_vp', ['hostname' => 'localhost', 'ifIndex' => 42, 'vp' => 7]);
        $legacy = new MetricNames()->storedAs($vp);
        $this->assertSame('atm-vp', $legacy?->measurement);
        $this->assertSame(['ifIndex' => 42, 'vp_id' => 7], $legacy->tagsOf($vp));
        $this->assertSame(['vp', '42', '7'], $legacy->rrdNameOf($vp));

        $poe = new MetricIdentity('port_poe', ['hostname' => 'localhost', 'id' => 12]);
        $legacy = new MetricNames()->storedAs($poe);
        $this->assertSame('poe', $legacy?->measurement);
        $this->assertSame(['port', 'id12', 'poe'], $legacy->rrdNameOf($poe));

        $ping = new MetricIdentity('ping', ['hostname' => 'localhost']);
        $legacy = new MetricNames()->storedAs($ping);
        $this->assertSame('icmp-perf', $legacy?->measurement);
        $this->assertNull($legacy->rrdNameOf($ping));
    }

    public function testCanonicalMetricsAreStoredAsIdentified(): void
    {
        LibrenmsConfig::set('datastore.canonical_metrics', true);
        $names = new MetricNames;

        $this->assertNull($names->storedAs($this->processor()));
        $this->assertNotNull($names->legacyOf($this->processor()));
    }

    public function testDiskIoKeepsItsStoredNames(): void
    {
        $metric = new MetricIdentity('ucd_diskio', ['hostname' => 'localhost', 'descr' => 'sda']);
        $legacy = new MetricNames()->legacyOf($metric);

        $this->assertNotNull($legacy);
        $this->assertSame('ucd_diskio', $legacy->measurement);
        $this->assertSame(['descr' => 'sda'], $legacy->tagsOf($metric));
        $this->assertSame(['ucd_diskio', 'sda'], $legacy->rrdNameOf($metric));
        $this->assertSame('localhost/ucd_diskio-sda.rrd', Rrd::metricName($metric)->relativePath());
    }

    public function testApplicationsKeepTheNamesTheyWereStoredWith(): void
    {
        $metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'ntp-client', 'app_id' => 5]);
        $legacy = new MetricNames()->storedAs($metric);

        $this->assertSame('app', $legacy?->measurement);
        $this->assertSame(['name' => 'ntp-client', 'app_id' => 5], $legacy->tagsOf($metric));
        $this->assertSame(['app', 'ntp-client', '5'], $legacy->rrdNameOf($metric));
        $this->assertSame('localhost/app-ntp-client-5.rrd', Rrd::metricName($metric)->relativePath());
    }

    public function testOslvMonitorKeepsAFilePerStat(): void
    {
        $names = new MetricNames;
        $totals = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'oslv_monitor', 'app_id' => 5]);
        $oslvm = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'oslv_monitor', 'app_id' => 5, 'oslvm' => 'www1']);

        $this->assertSame(['rrd_name' => ['app', 'oslv_monitor', '5', 'totals_rss'], 'dataset' => 'data'], $names->rrdLayoutOf($totals)?->locate($totals, 'rss'));
        $this->assertSame(['rrd_name' => ['app', 'oslv_monitor', '5', 'oslvm___www1___copy-on-write-faults'], 'dataset' => 'data'], $names->rrdLayoutOf($oslvm)?->locate($oslvm, 'copy-on-write-faults'));

        LibrenmsConfig::set('datastore.canonical_metrics', true);
        $this->assertNotNull($names->rrdLayoutOf($oslvm), 'the rrd layout does not change with canonical metrics');
    }

    public function testMetricsInOneFileHaveNoRrdLayout(): void
    {
        $names = new MetricNames;

        $this->assertNull($names->rrdLayoutOf(new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'ntp-client', 'app_id' => 5])));
        $this->assertNull($names->rrdLayoutOf($this->processor()));
    }

    public function testLabelsFillLegacyTags(): void
    {
        $sensor = new MetricIdentity('sensor', ['hostname' => 'localhost', 'class' => 'voltage', 'type' => 'rfc', 'index' => '7'], ['descr' => null]);

        $this->assertSame(['sensor_class' => 'voltage', 'sensor_type' => 'rfc', 'sensor_descr' => null, 'sensor_index' => '7'], new MetricNames()->storedAs($sensor)?->tagsOf($sensor));
    }

    public function testCanonicalTagsIncludeLabelsUnlessDisabled(): void
    {
        $sensor = new MetricIdentity('sensor', ['hostname' => 'localhost', 'class' => 'voltage', 'index' => '7'], ['descr' => 'PSU', 'empty' => null]);
        $names = new MetricNames;

        $this->assertSame(['hostname' => 'localhost', 'class' => 'voltage', 'index' => '7', 'descr' => 'PSU'], $names->tagsOf($sensor));

        LibrenmsConfig::set('datastore.descriptive_labels', false);
        $this->assertSame($sensor->tags, $names->tagsOf($sensor));
    }

    public function testAMetricThatWasAlwaysCleanHasNoOtherNames(): void
    {
        $this->assertNull(new MetricNames()->storedAs(new MetricIdentity('vm.cpu', ['cluster' => 'proxmox-abc', 'id' => 100])));
    }
}
