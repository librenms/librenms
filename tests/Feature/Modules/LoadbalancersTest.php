<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Component;
use App\Models\ComponentPref;
use App\Models\ComponentStatusLog;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Eventlog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\Loadbalancers;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class LoadbalancersTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testUnsupportedOsIsSkippedAndHasNoData(): void
    {
        $os = $this->os('generic');
        $module = new Loadbalancers;

        $this->assertFalse($module->shouldDiscover($os));
        $this->assertFalse($module->shouldPoll($os));
        $this->assertFalse($module->dataExists($os->getDevice()));
        $this->assertSame(0, $module->cleanup($os->getDevice()));
        $this->assertNull($module->dump($os->getDevice(), 'discovery'));
    }

    public function testDiscoveryReconcilesComponentsAndProtectsUnrelatedTypes(): void
    {
        $os = $this->os('f5');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        // Unrelated component from another module must remain untouched by discovery and cleanup
        $ntpComponent = Component::factory()->create([
            'device_id' => $device->device_id,
            'type' => 'ntp',
            'label' => '192.0.2.10',
        ]);

        $this->fakeSnmp([
            'ltmVirtualServName' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServName.1.65' => '/Common/vs-a',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServName.1.66' => '/Common/vs-b',
            ],
            'ltmVirtualServAddr' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr.1.65' => 'A0 5C 29 D8 00 00 FF FF',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr.1.66' => '0A 0A 0E 64',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServPort.1.65' => '443',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServPort.1.66' => '80',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool.1.65' => '/Common/pool-a',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool.1.66' => '/Common/pool-b',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.65' => '1',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.66' => '2',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.65' => 'The virtual server is available',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.66' => 'One pool member is down',
            ],
        ]);

        $this->assertTrue($module->shouldDiscover($os));
        $this->assertFalse($module->shouldPoll($os));

        $module->discover($os);

        $this->assertTrue($module->dataExists($device));
        $this->assertTrue($module->shouldPoll($os));

        $vsA = $device->components()->where('label', '/Common/vs-a')->with('prefs')->sole();
        $vsB = $device->components()->where('label', '/Common/vs-b')->with('prefs')->sole();

        $this->assertSame('160.92.41.216', $vsA->getPref('IP'));
        $this->assertSame(0, $vsA->status);
        $this->assertSame('', $vsA->error);
        $this->assertSame('10.10.14.100', $vsB->getPref('IP'));
        $this->assertSame(1, $vsB->status);
        $this->assertSame('One pool member is down', $vsB->error);
        $this->assertSame([0, 1], ComponentStatusLog::where('component_id', $vsB->id)->orderBy('id')->pluck('status')->all());

        // User disables and ignores vs-a; subsequent discovery must preserve both flags and delete removed vs-b
        $vsA->update(['disabled' => 1, 'ignore' => 1]);

        $this->fakeSnmp([
            'ltmVirtualServName' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServName.1.65' => '/Common/vs-a-renamed',
            ],
            'ltmVirtualServAddr' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr.1.65' => 'A0 5C 29 D8 00 00 FF FF',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServPort.1.65' => '8443',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool.1.65' => '/Common/pool-a',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.65' => '3',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.65' => 'All pool members are down',
            ],
        ]);

        $module->discover($os);

        $vsA->refresh()->load('prefs');
        $this->assertSame('/Common/vs-a-renamed', $vsA->label);
        $this->assertSame('8443', $vsA->getPref('port'));
        $this->assertSame(2, $vsA->status);
        $this->assertSame('All pool members are down', $vsA->error);
        $this->assertSame(1, $vsA->disabled);
        $this->assertSame(1, $vsA->ignore);
        $this->assertModelMissing($vsB);
        $this->assertFalse(ComponentPref::where('component', $vsB->id)->exists());
        $this->assertFalse($module->shouldPoll($os), 'Disabled components should not trigger polling');

        $this->assertSame(1, $module->cleanup($device));
        $this->assertModelExists($ntpComponent);
    }

    public function testSnmpConnectionErrorPreservesExistingComponentsDuringDiscoveryAndPolling(): void
    {
        $os = $this->os('f5');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        $vs = Component::factory()->create([
            'device_id' => $device->device_id,
            'type' => 'f5-ltm-vs',
            'label' => '/Common/vs-1',
            'status' => 0,
            'error' => '',
        ]);
        ComponentPref::create(['component' => $vs->id, 'attribute' => 'UID', 'value' => '1.65']);
        ComponentPref::create(['component' => $vs->id, 'attribute' => 'hash', 'value' => hash('crc32', '1.65')]);

        $timeout = new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numericIndex')->andReturnSelf();
        $query->shouldReceive('walk', 'get')->andReturn($timeout);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldNotReceive('write');

        $module->discover($os);
        $this->assertModelExists($vs);

        $module->poll($os, $datastore);
        $this->assertSame(0, $vs->fresh()->status);
    }

    public function testF5CertificatesDiscoveryAndPollingCalculateExpirationStatus(): void
    {
        $this->travelTo(Carbon::create(2026, 6, 1, 0, 0, 0, 'UTC'));
        $now = Carbon::now()->getTimestamp();

        $os = $this->os('f5');
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'sysCertificateFileObjectExpirationDate' => [
                'F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate["/Common/ok.crt"]' => (string) ($now + 60 * 86400),
                'F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate["/Common/warn.crt"]' => (string) ($now + 20 * 86400),
                'F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate["/Common/crit.crt"]' => (string) ($now + 5 * 86400),
                'F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate["/Common/expired.crt"]' => (string) ($now - 2 * 86400),
            ],
        ]);

        $module->discover($os);

        $certs = $os->getDevice()->components()->where('type', 'f5-cert')->with('prefs')->get()->keyBy('label');
        $this->assertSame(0, $certs['/Common/ok.crt']->status);
        $this->assertSame('60', $certs['/Common/ok.crt']->getPref('daysLeft'));
        $this->assertSame(1, $certs['/Common/warn.crt']->status);
        $this->assertSame('WARNING: Certificate is about to expire in 20 days!', $certs['/Common/warn.crt']->error);
        $this->assertSame(2, $certs['/Common/crit.crt']->status);
        $this->assertSame('CRITICAL: Certificate is about to expire in 5 days!', $certs['/Common/crit.crt']->error);
        $this->assertSame(2, $certs['/Common/expired.crt']->status);
        $this->assertSame('CRITICAL: Certificate is expired!', $certs['/Common/expired.crt']->error);

        // Advance time 45 days so ok.crt enters warning state on poll
        $this->travelTo(Carbon::create(2026, 7, 16, 0, 0, 0, 'UTC'));
        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $okCert = $certs['/Common/ok.crt']->fresh()->load('prefs');
        $this->assertSame(1, $okCert->status);
        $this->assertSame('15', $okCert->getPref('daysLeft'));
        $this->assertSame('WARNING: Certificate is about to expire in 15 days!', $okCert->error);
        $this->assertSame([], $writes);
    }

    public function testF5VirtualServerPollingWritesTrafficAndCurrconnsAndSkipsAbsentTypes(): void
    {
        $os = $this->os('f5');
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'ltmVirtualServName' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServName.1.65' => '/Common/vs-web',
            ],
            'ltmVirtualServAddr' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr.1.65' => '0A 00 00 01',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServPort.1.65' => '443',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool.1.65' => '/Common/pool-web',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.65' => '1',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.65' => 'Available',
            ],
        ]);
        $module->discover($os);

        $walkedOids = [];
        $this->fakeSnmp([
            'ltmVirtualServStatClientPktsIn' => [
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsIn.1.65' => '100',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsOut.1.65' => '200',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesIn.1.65' => '3000',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesOut.1.65' => '4000',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientTotConns.1.65' => '50',
                'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientCurConns.1.65' => '12',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.65' => '2',
                'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.65' => 'Degraded',
            ],
        ], $walkedOids);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        // Only the VS walk should run; absent cert/bwc/pool/member/gtm walks must be skipped
        $this->assertSame(['ltmVirtualServStatClientPktsIn'], $walkedOids);

        $vs = $os->getDevice()->components()->where('type', 'f5-ltm-vs')->sole();
        $this->assertSame(1, $vs->status, 'Yellow availability state (2) should map to warning (1)');
        $this->assertSame('Degraded', $vs->error);

        $hash = hash('crc32', '1.65');
        $this->assertCount(2, $writes);
        $this->assertSame(['f5-ltm-vs', '/Common/vs-web', $hash], $writes[0]['rrd_name']);
        $this->assertSame([
            'pktsin' => '100',
            'pktsout' => '200',
            'bytesin' => '3000',
            'bytesout' => '4000',
            'totconns' => '50',
        ], $writes[0]['fields']);
        $this->assertSame(['f5-ltm-vs', '/Common/vs-web', $hash, 'currconns'], $writes[1]['rrd_name']);
        $this->assertSame(['currconns' => '12'], $writes[1]['fields']);
    }

    public function testF5GtmIsDiscoveredOnlyWhenProvisionedAndPolledForStatusAndMetrics(): void
    {
        $os = $this->os('f5');
        $module = new Loadbalancers;

        // Provision level 1 (none) skips GTM discovery
        $this->fakeSnmp([
            'sysModuleAllocationProvisionLevel.3.103.116.109' => [
                'F5-BIGIP-SYSTEM-MIB::sysModuleAllocationProvisionLevel.3.103.116.109' => '1',
            ],
            'gtmWideipStatusName' => [
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName.1.65' => 'app.example.com',
            ],
        ]);
        $module->discover($os);
        $this->assertSame(0, $os->getDevice()->components()->count());

        // Provision level 3 (nominal) discovers GTM Wide IPs and Pools
        $this->fakeSnmp([
            'sysModuleAllocationProvisionLevel.3.103.116.109' => [
                'F5-BIGIP-SYSTEM-MIB::sysModuleAllocationProvisionLevel.3.103.116.109' => '3',
            ],
            'gtmWideipStatusName' => [
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName.1.65' => 'app.example.com',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState.1.65' => '1',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason.1.65' => 'Available',
            ],
            'gtmPoolStatName' => [
                'F5-BIGIP-GLOBAL-MIB::gtmPoolStatName.1.66' => 'pool-app',
            ],
        ]);
        $module->discover($os);

        $wide = $os->getDevice()->components()->where('type', 'f5-gtm-wide')->sole();
        $pool = $os->getDevice()->components()->where('type', 'f5-gtm-pool')->sole();
        $this->assertSame('app.example.com', $wide->label);
        $this->assertSame('pool-app', $pool->label);
        $this->assertNull($pool->error);

        $this->fakeSnmp([
            'gtmWideipStatRequests' => [
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatRequests.1.65' => '500',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatResolutions.1.65' => '480',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatDropped.1.65' => '20',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState.1.65' => '3',
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason.1.65' => 'No active pools',
            ],
            'gtmPoolStatPreferred' => [
                'F5-BIGIP-GLOBAL-MIB::gtmPoolStatPreferred.1.66' => '480',
                'F5-BIGIP-GLOBAL-MIB::gtmPoolStatDropped.1.66' => '5',
            ],
        ]);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $wide->refresh();
        $this->assertSame(2, $wide->status);
        $this->assertSame('No active pools', $wide->error);
        $this->assertCount(2, $writes);
        $this->assertSame(['requests' => '500', 'resolved' => '480', 'dropped' => '20'], $writes[0]['fields']);
        $this->assertSame(['resolved' => '480', 'dropped' => '5'], $writes[1]['fields']);
    }

    public function testAcosDiscoveryAndPollingHandleWeightMissingStatusL7MetricsAndStatusEventlog(): void
    {
        $os = $this->os('acos');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'axVirtualServerStatAddress' => [
                'A10-AX-MIB::axVirtualServerStatAddress.1.1' => '10.0.0.10',
                'A10-AX-MIB::axVirtualServerStatName.1.1' => 'vs-web',
                'A10-AX-MIB::axVirtualServerStatStatus.1.1' => '1',
                'A10-AX-MIB::axVirtualServerStatDisplayStatus.1.1' => '1',
            ],
            'axServiceGroupMemberStatName' => [
                'A10-AX-MIB::axServiceGroupMemberStatName.2.2' => 'sg-web',
                'A10-AX-MIB::axServiceGroupMemberStatAddrType.2.2' => '2',
                'A10-AX-MIB::axServerNameInServiceGroupMemberStat.2.2' => 'web1',
                'A10-AX-MIB::axServerPortNumInServiceGroupMemberStat.2.2' => '80',
                'A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat.2.2' => '1',
            ],
            'axServiceGroupNameInMember' => [
                'A10-AX-MIB::axServiceGroupNameInMember.2.2' => 'sg-web',
                'A10-AX-MIB::axServiceGroupMemberAddrType.2.2' => '2',
                'A10-AX-MIB::axServerNameInServiceGroupMember.2.2' => 'web1',
                'A10-AX-MIB::axServerPortNumInServiceGroupMember.2.2' => '80',
                'A10-AX-MIB::axServerPortPriorityInServiceGroupMember.2.2' => '5',
            ],
            'axServerStatAddress' => [
                'A10-AX-MIB::axServerStatAddress.3.3' => '10.1.0.1',
                'A10-AX-MIB::axServerStatName.3.3' => 'web1',
                'A10-AX-MIB::axServerStatServerStatus.3.3' => '1',
            ],
            'axServerName' => [
                'A10-AX-MIB::axServerName.4.1' => 'web1',
                'A10-AX-MIB::axServerEnabledState.4.1' => '1',
                'A10-AX-MIB::axServerHealthMonitor.4.1' => 'http',
            ],
            'axServerEntry.7' => [
                'A10-AX-MIB::axServerEntry.7.4.1' => '10',
            ],
        ]);

        $module->discover($os);

        $vs = $device->components()->where('type', 'acos-slb-vs')->sole();
        $server = $device->components()->where('type', 'acos-slb-server')->with('prefs')->sole();
        $this->assertSame('10', $server->getPref('weight'));
        $this->assertSame(0, $vs->status);

        // Poll with VS transitioning to Down (2), member with traffic + responsetime, server with null status (keeps 0)
        $this->fakeSnmp([
            'axVirtualServerStatPktsIn' => [
                'A10-AX-MIB::axVirtualServerStatPktsIn.1.1' => '10',
                'A10-AX-MIB::axVirtualServerStatBytesIn.1.1' => '100',
                'A10-AX-MIB::axVirtualServerStatPktsOut.1.1' => '20',
                'A10-AX-MIB::axVirtualServerStatBytesOut.1.1' => '200',
                'A10-AX-MIB::axVirtualServerStatTotConns.1.1' => '5',
                'A10-AX-MIB::axVirtualServerStatCurConns.1.1' => '2',
                'A10-AX-MIB::axVirtualServerStatStatus.1.1' => '2',
                'A10-AX-MIB::axVirtualServerStatDisplayStatus.1.1' => '4',
                'A10-AX-MIB::axVirtualServerStatTotalL7Reqs.1.1' => '50',
                'A10-AX-MIB::axVirtualServerStatTotalCurrL7Reqs.1.1' => '3',
                'A10-AX-MIB::axVirtualServerStatTotalSuccL7Reqs.1.1' => '49',
                'A10-AX-MIB::axVirtualServerStatPeakConns.1.1' => '8',
            ],
            'axServiceGroupMemberStatPktsIn' => [
                'A10-AX-MIB::axServiceGroupMemberStatPktsIn.2.2' => '11',
                'A10-AX-MIB::axServiceGroupMemberStatBytesIn.2.2' => '110',
                'A10-AX-MIB::axServiceGroupMemberStatPktsOut.2.2' => '22',
                'A10-AX-MIB::axServiceGroupMemberStatBytesOut.2.2' => '220',
                'A10-AX-MIB::axServiceGroupMemberStatTotConns.2.2' => '6',
                'A10-AX-MIB::axServiceGroupMemberStatCurConns.2.2' => '1',
                'A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat.2.2' => '1',
                'A10-AX-MIB::axServiceGroupMemberStatResponseTime.2.2' => '42',
                'A10-AX-MIB::axServiceGroupMemberStatPeakConns.2.2' => '9',
            ],
            'axServerStatServerPktsIn' => [
                'A10-AX-MIB::axServerStatServerPktsIn.3.3' => '15',
            ],
        ]);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $vs->refresh();
        $this->assertSame(2, $vs->status);
        $this->assertSame('Virtual Server is Down', $vs->error);
        $this->assertSame(0, $server->fresh()->status, 'Missing status column must keep previous status');

        // VS writes traffic + L7, member writes traffic + responsetime (no L7), server writes traffic + L7
        $measurements = array_column($writes, 'measurement');
        $this->assertSame(['acos-slb-vs', 'acos-slb-vs-l7', 'acos-slb-member', 'acos-slb-server', 'acos-slb-server-l7'], $measurements);
        $this->assertSame('42', $writes[2]['fields']['responsetime']);
        $this->assertSame(['l7reqs' => '50', 'l7succreqs' => '49', 'l7currreqs' => '3'], $writes[1]['fields']);

        $event = Eventlog::where('device_id', $device->device_id)
            ->where('type', 'acos-slb')
            ->sole();
        $this->assertSame("Component $vs->id: Virtual Server 'vs-web' (10.0.0.10) is now: Virtual Server is Down", $event->message);
        $this->assertSame(Severity::Error, $event->severity);
    }

    private function os(string $osName): OS
    {
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturn(new SnmpResponse(['SNMPv2-MIB::sysObjectID.0' => '.1.3.6.1.4.1.3375.2.1.3.4.94']));
        $this->app->instance(SnmpBackendInterface::class, $backend);

        $device = Device::factory()->create(['os' => $osName]);
        DevicePollingMethod::factory()->for($device)->create();
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }

    /**
     * @param  array<string, array<string, string>>  $responses  keyed by first OID suffix (after ::)
     * @param  list<string>  $calledOids
     */
    private function fakeSnmp(array $responses, array &$calledOids = []): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numericIndex')->andReturnSelf();
        $query->shouldReceive('walk', 'get')->andReturnUsing(function (array|string $oids) use ($responses, &$calledOids): SnmpResponse {
            $first = Str::after(Arr::wrap($oids)[0], '::');
            $calledOids[] = $first;

            return new SnmpResponse($responses[$first] ?? []);
        });
        $this->app->instance(SnmpQueryBuilder::class, $query);
    }

    /**
     * @param  list<array{measurement: string, fields: array<string, mixed>, tags: array<string, mixed>, rrd_name: mixed}>  $writes
     */
    private function collectWrites(array &$writes): WriteInterface
    {
        $datastore = Mockery::mock(WriteInterface::class);
        $datastore->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$writes): void {
            $this->assertSame(
                array_keys($fields),
                array_map(fn (string $ds): string => explode(':', $ds)[1], $meta['rrd_def']->getArguments()),
            );
            $writes[] = [
                'measurement' => $measurement,
                'fields' => $fields,
                'tags' => $tags,
                'rrd_name' => $meta['rrd_name'],
            ];
        });

        return $datastore;
    }
}
