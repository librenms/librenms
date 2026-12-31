<?php

declare(strict_types=1);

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

        $tunnel = new MetricIdentity('vpn_tunnel', ['hostname' => 'localhost', 'index' => '192.0.2.1']);
        $legacy = new MetricNames()->storedAs($tunnel);
        $this->assertSame('ipsectunnel', $legacy?->measurement);
        $this->assertSame(['address' => '192.0.2.1'], $legacy->tagsOf($tunnel));
        $this->assertSame(['ipsectunnel', '192.0.2.1'], $legacy->rrdNameOf($tunnel));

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

    public function testLoadbalancersKeepLegacyF5AndAcosNamesWhileNewOsUseCanonical(): void
    {
        $names = new MetricNames;

        $f5Vs = new MetricIdentity('loadbalancer', ['hostname' => 'f5.local', 'type' => 'virtual_server', 'index' => 'deadbeef'], ['name' => '/Common/web', 'os' => 'f5']);
        $legacy = $names->storedAs($f5Vs);
        $this->assertNotNull($legacy);
        $this->assertSame('f5-ltm-vs', $legacy->measurement);
        $this->assertSame(['f5-ltm-vs', '/Common/web', 'deadbeef'], $legacy->rrdNameOf($f5Vs));

        $f5Curr = new MetricIdentity('loadbalancer_currconns', ['hostname' => 'f5.local', 'type' => 'pool_member', 'index' => 'deadbeef'], ['name' => 'node1', 'pool' => '/Common/pool1', 'os' => 'f5']);
        $legacyCurr = $names->storedAs($f5Curr);
        $this->assertNotNull($legacyCurr);
        $this->assertSame(['f5-ltm-poolmember', '/Common/pool1', 'deadbeef', 'currconns'], $legacyCurr->rrdNameOf($f5Curr));
        $this->assertSame('currconns', $legacyCurr->rrdField('curconns'));

        $acosMember = new MetricIdentity('loadbalancer_currconns', ['hostname' => 'acos.local', 'type' => 'pool_member', 'index' => '12345678'], ['name' => 'web1', 'port' => 80, 'os' => 'acos']);
        $legacyAcos = $names->storedAs($acosMember);
        $this->assertNotNull($legacyAcos);
        $this->assertSame('acos-slb-member', $legacyAcos->measurement);
        $this->assertSame(['acos-slb-member', 'web1:80', '12345678'], $legacyAcos->rrdNameOf($acosMember));
        $this->assertSame('curconns', $legacyAcos->rrdField('curconns'));

        $generic = new MetricIdentity('loadbalancer', ['hostname' => 'ha.local', 'type' => 'virtual_server', 'index' => '12345678'], ['name' => 'web', 'os' => 'haproxy']);
        $this->assertNull($names->storedAs($generic));
    }
}
