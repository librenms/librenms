<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Eventlog;
use App\Models\Loadbalancer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Data\Store\Datastore;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\Datastore as DatastoreContract;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\Loadbalancers;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Util\Oid;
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
    }

    public function testDiscoverySyncsRowsAndLogsStatusChanges(): void
    {
        $os = $this->os('f5');
        $device = $os->getDevice();
        $otherDeviceLb = Loadbalancer::factory()->for(Device::factory())->create();
        $module = new Loadbalancers;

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
        $this->assertSame(0, Eventlog::where('device_id', $device->device_id)->where('type', 'loadbalancer')->count());

        $vsA = $device->loadbalancers()->where('name', '/Common/vs-a')->sole();
        $vsB = $device->loadbalancers()->where('name', '/Common/vs-b')->sole();

        $this->assertSame('160.92.41.216', $vsA->address);
        $this->assertSame(443, $vsA->port);
        $this->assertSame('/Common/pool-a', $vsA->pool);
        $this->assertSame(LoadBalancerStatus::Ok, $vsA->status);
        $this->assertNull($vsA->status_message);

        $this->assertSame('10.10.14.100', $vsB->address);
        $this->assertSame(LoadBalancerStatus::Warning, $vsB->status);
        $this->assertSame('One pool member is down', $vsB->status_message);

        // Subsequent discovery updates vs-a status (logging event) and deletes removed vs-b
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

        $vsA->refresh();
        $this->assertSame('/Common/vs-a-renamed', $vsA->name);
        $this->assertSame(8443, $vsA->port);
        $this->assertSame(LoadBalancerStatus::Error, $vsA->status);
        $this->assertSame('All pool members are down', $vsA->status_message);
        $this->assertModelMissing($vsB);

        $event = Eventlog::where('device_id', $device->device_id)
            ->where('type', 'loadbalancer')
            ->sole();
        $this->assertSame("Virtual Server '/Common/vs-a-renamed' is now: All pool members are down", $event->message);
        $this->assertSame(Severity::Error, $event->severity);

        $this->assertSame(1, $module->cleanup($device));
        $this->assertModelExists($otherDeviceLb);
    }

    public function testPartialSnmpTimeoutDuringPollStillSavesEarlierTypeStatusChanges(): void
    {
        $os = $this->os('f5');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        $vs = Loadbalancer::factory()->for($device)->create([
            'type' => LoadBalancerType::VirtualServer,
            'lb_index' => '1.65',
            'name' => '/Common/vs-1',
            'status' => LoadBalancerStatus::Ok,
        ]);
        $member = Loadbalancer::factory()->for($device)->create([
            'type' => LoadBalancerType::PoolMember,
            'lb_index' => '2.65',
            'name' => 'node-1',
            'pool' => '/Common/pool-1',
            'status' => LoadBalancerStatus::Ok,
        ]);

        $timeout = new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numericIndex')->andReturnSelf();
        $query->shouldReceive('walk')->andReturnUsing(function (array|string $oids) use ($timeout): SnmpResponse {
            $first = Str::after(Arr::wrap($oids)[0], '::');
            if ($first === 'ltmVirtualServStatClientPktsIn') {
                return new SnmpResponse([
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsIn.1.65' => '10',
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsOut.1.65' => '20',
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesIn.1.65' => '100',
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesOut.1.65' => '200',
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientTotConns.1.65' => '5',
                    'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientCurConns.1.65' => '2',
                    'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState.1.65' => '3',
                    'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason.1.65' => 'Pool offline',
                ]);
            }

            return $timeout;
        });
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $this->assertSame(LoadBalancerStatus::Error, $vs->fresh()->status);
        $this->assertSame('Pool offline', $vs->fresh()->status_message);
        $this->assertSame(LoadBalancerStatus::Ok, $member->fresh()->status);
        $this->assertSame(1, Eventlog::where('device_id', $device->device_id)->where('type', 'loadbalancer')->count());
    }

    public function testF5DisabledPoolMembersReportDisabledStatusAndCorrectPoolActionLabels(): void
    {
        $os = $this->os('f5');
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'ltmPoolName' => [
                'F5-BIGIP-LOCAL-MIB::ltmPoolName.1.1' => '/Common/pool-1',
            ],
            'ltmPoolLbMode' => [
                'F5-BIGIP-LOCAL-MIB::ltmPoolLbMode.1.1' => '0',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers.1.1' => '2',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable.1.1' => '1',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction.1.1' => '5',
                'F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt.1.1' => '1',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMonitorRule.1.1' => '/Common/http',
            ],
            'ltmPoolMemberPoolName' => [
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName.2.1' => '/Common/pool-1',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName.2.2' => '/Common/pool-1',
            ],
            'ltmPoolMemberAddr' => [
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberAddr.2.1' => '0A 00 00 01',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPort.2.1' => '80',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberNodeName.2.1' => 'node-disabled',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState.2.1' => '1',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState.2.1' => '2',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason.2.1' => 'Member manually disabled',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberAddr.2.2' => '0A 00 00 02',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPort.2.2' => '80',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberNodeName.2.2' => 'node-parent-disabled',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState.2.2' => '3',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState.2.2' => '3',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason.2.2' => '',
            ],
        ]);

        $module->discover($os);

        $pool = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::Pool)->sole();
        $this->assertSame('None', $pool->extra('pool_down_action'));
        $this->assertSame('Minimum Pool Members not met. Action taken: None', $pool->status_message);

        $members = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::PoolMember)->get()->keyBy('name');
        $this->assertSame(LoadBalancerStatus::Disabled, $members['node-disabled']->status);
        $this->assertSame('Member manually disabled', $members['node-disabled']->status_message);
        $this->assertSame(LoadBalancerStatus::Disabled, $members['node-parent-disabled']->status);
        $this->assertSame('Pool Member is Disabled', $members['node-parent-disabled']->status_message);
    }

    public function testSnmpConnectionErrorPreservesExistingRowsDuringDiscoveryAndPolling(): void
    {
        $os = $this->os('f5');
        $module = new Loadbalancers;

        $vs = Loadbalancer::factory()->for($os->getDevice())->create([
            'type' => LoadBalancerType::VirtualServer,
            'lb_index' => '1.65',
            'name' => '/Common/vs-1',
            'status' => LoadBalancerStatus::Ok,
        ]);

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
        $this->assertSame(LoadBalancerStatus::Ok, $vs->fresh()->status);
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

        $certs = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::Certificate)->get()->keyBy('name');
        $this->assertSame(LoadBalancerStatus::Ok, $certs['/Common/ok.crt']->status);
        $this->assertSame(60, $certs['/Common/ok.crt']->extra('days_left'));
        $this->assertSame(LoadBalancerStatus::Warning, $certs['/Common/warn.crt']->status);
        $this->assertSame('WARNING: Certificate is about to expire in 20 days!', $certs['/Common/warn.crt']->status_message);
        $this->assertSame(LoadBalancerStatus::Error, $certs['/Common/crit.crt']->status);
        $this->assertSame('CRITICAL: Certificate is about to expire in 5 days!', $certs['/Common/crit.crt']->status_message);
        $this->assertSame(LoadBalancerStatus::Error, $certs['/Common/expired.crt']->status);
        $this->assertSame('CRITICAL: Certificate is expired!', $certs['/Common/expired.crt']->status_message);

        // Advance time 45 days so ok.crt enters warning state on poll
        $this->travelTo(Carbon::create(2026, 7, 16, 0, 0, 0, 'UTC'));
        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $okCert = $certs['/Common/ok.crt']->fresh();
        $this->assertSame(LoadBalancerStatus::Warning, $okCert->status);
        $this->assertSame(15, $okCert->extra('days_left'));
        $this->assertSame('WARNING: Certificate is about to expire in 15 days!', $okCert->status_message);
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

        $this->assertSame(['ltmVirtualServStatClientPktsIn'], $walkedOids);

        $vs = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::VirtualServer)->sole();
        $this->assertSame(LoadBalancerStatus::Warning, $vs->status);
        $this->assertSame('Degraded', $vs->status_message);

        $hash = hash('crc32', '1.65');
        $this->assertCount(1, $writes);
        $this->assertSame('loadbalancer', $writes[0]['measurement']);
        $this->assertSame([
            'hostname' => $os->getDevice()->hostname,
            'type' => 'virtual_server',
            'index' => $hash,
            'name' => '/Common/vs-web',
        ], $writes[0]['tags']);
        $this->assertSame([
            'pktsin' => '100',
            'pktsout' => '200',
            'bytesin' => '3000',
            'bytesout' => '4000',
            'totconns' => '50',
            'curconns' => '12',
        ], $writes[0]['fields']);
    }

    public function testF5GtmIsDiscoveredOnlyWhenProvisionedAndPolledForStatusAndMetrics(): void
    {
        $os = $this->os('f5');
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'sysModuleAllocationProvisionLevel.3.103.116.109' => [
                'F5-BIGIP-SYSTEM-MIB::sysModuleAllocationProvisionLevel.3.103.116.109' => '1',
            ],
            'gtmWideipStatusName' => [
                'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName.1.65' => 'app.example.com',
            ],
        ]);
        $module->discover($os);
        $this->assertSame(0, $os->getDevice()->loadbalancers()->count());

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

        $wide = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::WideIp)->sole();
        $pool = $os->getDevice()->loadbalancers()->where('type', LoadBalancerType::GslbPool)->sole();
        $this->assertSame('app.example.com', $wide->name);
        $this->assertSame('pool-app', $pool->name);
        $this->assertSame(LoadBalancerStatus::Ok, $pool->status);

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
        $this->assertSame(LoadBalancerStatus::Error, $wide->status);
        $this->assertSame('No active pools', $wide->status_message);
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

        $vs = $device->loadbalancers()->where('type', LoadBalancerType::VirtualServer)->sole();
        $server = $device->loadbalancers()->where('type', LoadBalancerType::RealServer)->sole();
        $this->assertSame(10, $server->extra('weight'));
        $this->assertSame(LoadBalancerStatus::Ok, $vs->status);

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
        $this->assertSame(LoadBalancerStatus::Error, $vs->status);
        $this->assertSame('Virtual Server is Down', $vs->status_message);
        $this->assertSame(LoadBalancerStatus::Ok, $server->fresh()->status, 'Missing status column must keep previous status');

        $measurements = array_column($writes, 'measurement');
        $this->assertSame(['loadbalancer', 'loadbalancer_l7', 'loadbalancer', 'loadbalancer', 'loadbalancer_l7'], $measurements);
        $this->assertSame('42', $writes[2]['fields']['responsetime']);
        $this->assertSame('pool_member', $writes[2]['tags']['type']);
        $this->assertSame(hash('crc32', '2.2'), $writes[2]['tags']['index']);
        $this->assertSame(['l7reqs' => '50', 'l7succreqs' => '49', 'l7currreqs' => '3'], $writes[1]['fields']);

        $event = Eventlog::where('device_id', $device->device_id)
            ->where('type', 'loadbalancer')
            ->sole();
        $this->assertSame("Virtual Server 'vs-web' is now: Virtual Server is Down", $event->message);
        $this->assertSame(Severity::Error, $event->severity);
    }

    public function testCiscoAceDiscoveryAndPollingCoverVirtualServersPoolsMembersAndRealServers(): void
    {
        $os = $this->os('acsw');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        $farmWeb = '9.' . Oid::encodeString('farm-web');
        $farmDown = '9.' . Oid::encodeString('farm-down');
        $rserver1 = '9.' . Oid::encodeString('web1');
        $rserver2 = '9.' . Oid::encodeString('web2');
        $member1 = '9.' . Oid::encodeString('farm-web') . '.' . Oid::encodeString('web1') . '.8080';
        $member2 = '9.' . Oid::encodeString('farm-web') . '.' . Oid::encodeString('web2') . '.0';

        $this->fakeSnmp([
            'slbVServerClassMap' => [
                'CISCO-SLB-MIB::slbVServerClassMap.9.7' => 'class-map-vip-web',
                'CISCO-SLB-MIB::slbVServerPolicyMap.9.7' => 'policy-prod',
                'CISCO-SLB-MIB::slbVServerState.9.7' => '2',
                'CISCO-SLB-MIB::slbVServerStateChangeDescr.9.7' => 'OK',
                'CISCO-SLB-MIB::slbVServerClassMap.9.8' => 'vip-disabled',
                'CISCO-SLB-MIB::slbVServerState.9.8' => '1',
                'CISCO-SLB-MIB::slbVServerStateChangeDescr.9.8' => '',
            ],
            'slbVServerIpAddress' => [
                'CISCO-SLB-MIB::slbVServerIpAddress.9.7.1' => '0A 00 00 0A',
                'CISCO-SLB-MIB::slbVServerPortLow.9.7.1' => '443',
                'CISCO-SLB-MIB::slbVServerIpAddress.9.8.1' => '10.0.0.11',
                'CISCO-SLB-MIB::slbVServerPortLow.9.8.1' => '0',
            ],
            'slbServerFarmPredictor' => [
                "CISCO-SLB-MIB::slbServerFarmPredictor.$farmWeb" => '2',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmState.$farmWeb" => '1',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmDescription.$farmWeb" => 'Web tier',
                "CISCO-SLB-MIB::slbServerFarmPredictor.$farmDown" => '1',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmState.$farmDown" => '2',
            ],
            'cesRserverIpAddress' => [
                "CISCO-ENHANCED-SLB-MIB::cesRserverIpAddress.$rserver1" => '0A 01 00 01',
                "CISCO-ENHANCED-SLB-MIB::cesRserverDescription.$rserver1" => 'Primary node',
                "CISCO-ENHANCED-SLB-MIB::cesRserverAdminWeight.$rserver1" => '10',
                "CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus.$rserver1" => '1',
                "CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus.$rserver1" => '2',
                "CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr.$rserver1" => 'Server is now operational',
                "CISCO-ENHANCED-SLB-MIB::cesRserverIpAddress.$rserver2" => '0A 01 00 02',
                "CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus.$rserver2" => '2',
                "CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus.$rserver2" => '9',
                "CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr.$rserver2" => 'Admin out of service',
            ],
            'cesServerFarmRserverOperWeight' => [
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight.$member1" => '8',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus.$member1" => '1',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus.$member1" => '2',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr.$member1" => 'Server is now operational',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight.$member2" => '4',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus.$member2" => '1',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus.$member2" => '9',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr.$member2" => 'Health probe failed',
                'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight.9.99' => '1',
            ],
        ]);

        $this->assertTrue($module->shouldDiscover($os));
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));

        $vservers = $device->loadbalancers()->where('type', LoadBalancerType::VirtualServer)->get()->keyBy('name');
        $this->assertSame('10.0.0.10', $vservers['vip-web']->address);
        $this->assertSame(443, $vservers['vip-web']->port);
        $this->assertSame('policy-prod', $vservers['vip-web']->extra('policy_map'));
        $this->assertSame(LoadBalancerStatus::Ok, $vservers['vip-web']->status);
        $this->assertNull($vservers['vip-web']->status_message);

        $this->assertSame('10.0.0.11', $vservers['vip-disabled']->address);
        $this->assertNull($vservers['vip-disabled']->port);
        $this->assertSame(LoadBalancerStatus::Disabled, $vservers['vip-disabled']->status);
        $this->assertSame('Out of Service', $vservers['vip-disabled']->status_message);

        $pools = $device->loadbalancers()->where('type', LoadBalancerType::Pool)->get()->keyBy('name');
        $this->assertSame('Least Connections', $pools['farm-web']->extra('predictor'));
        $this->assertSame('Web tier', $pools['farm-web']->extra('description'));
        $this->assertSame(LoadBalancerStatus::Ok, $pools['farm-web']->status);
        $this->assertSame(LoadBalancerStatus::Error, $pools['farm-down']->status);
        $this->assertSame('Server Farm is Inactive', $pools['farm-down']->status_message);

        $realServers = $device->loadbalancers()->where('type', LoadBalancerType::RealServer)->get()->keyBy('name');
        $this->assertSame('10.1.0.1', $realServers['web1']->address);
        $this->assertSame(10, $realServers['web1']->extra('weight'));
        $this->assertSame('Primary node', $realServers['web1']->extra('description'));
        $this->assertSame(LoadBalancerStatus::Ok, $realServers['web1']->status);
        $this->assertSame(LoadBalancerStatus::Disabled, $realServers['web2']->status);
        $this->assertSame('Admin out of service', $realServers['web2']->status_message);

        $members = $device->loadbalancers()->where('type', LoadBalancerType::PoolMember)->get()->keyBy('name');
        $this->assertCount(2, $members);
        $this->assertSame('farm-web', $members['web1']->pool);
        $this->assertSame('10.1.0.1', $members['web1']->address);
        $this->assertSame(8080, $members['web1']->port);
        $this->assertSame(8, $members['web1']->extra('weight'));
        $this->assertSame(LoadBalancerStatus::Ok, $members['web1']->status);
        $this->assertNull($members['web2']->port);
        $this->assertSame('10.1.0.2', $members['web2']->address);
        $this->assertSame(LoadBalancerStatus::Error, $members['web2']->status);
        $this->assertSame('Health probe failed', $members['web2']->status_message);

        $this->fakeSnmp([
            'slbVServerState' => [
                'CISCO-SLB-MIB::slbVServerState.9.7' => '4',
                'CISCO-SLB-MIB::slbVServerStateChangeDescr.9.7' => 'Server Farm failed',
                'CISCO-SLB-MIB::slbVServerNumberOfConnections.9.7' => '15',
                'CISCO-SLB-MIB::slbVServerTotalConnections.9.7' => '500',
                'CISCO-SLB-MIB::slbVServerDroppedConnections.9.7' => '3',
                'CISCO-SLB-MIB::slbVServerClientPacketCounts.9.7' => '100',
                'CISCO-SLB-MIB::slbVServerPacketCounts.9.7' => '200',
                'CISCO-SLB-MIB::slbVServerClientByteCounts.9.7' => '1000',
                'CISCO-SLB-MIB::slbVServerByteCounts.9.7' => '2000',
            ],
            'cslbxServerFarmState' => [
                "CISCO-SLB-EXT-MIB::cslbxServerFarmState.$farmWeb" => '2',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmTotalConns.$farmWeb" => '400',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmCurrConns.$farmWeb" => '12',
                "CISCO-SLB-EXT-MIB::cslbxServerFarmFailedConns.$farmWeb" => '4',
            ],
            'cesServerFarmRserverAdminStatus' => [
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus.$member1" => '1',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus.$member1" => '16',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr.$member1" => '',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverTotalConns.$member1" => '250',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverCurrentConns.$member1" => '7',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverFailedConns.$member1" => '2',
                "CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverDroppedConns.$member1" => '1',
            ],
            'cesRserverAdminStatus' => [
                "CISCO-ENHANCED-SLB-MIB::cesRserverTotalConns.$rserver1" => '300',
                "CISCO-ENHANCED-SLB-MIB::cesRserverCurrConns.$rserver1" => '9',
                "CISCO-ENHANCED-SLB-MIB::cesRserverFailedConns.$rserver1" => '1',
            ],
        ]);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $this->assertSame(LoadBalancerStatus::Error, $vservers['vip-web']->fresh()->status);
        $this->assertSame('Server Farm failed', $vservers['vip-web']->fresh()->status_message);
        $this->assertSame(LoadBalancerStatus::Error, $pools['farm-web']->fresh()->status);
        $this->assertSame(LoadBalancerStatus::Warning, $members['web1']->fresh()->status);
        $this->assertSame('Standby', $members['web1']->fresh()->status_message);
        $this->assertSame(LoadBalancerStatus::Ok, $realServers['web1']->fresh()->status, 'Missing status column must keep previous status');

        $byType = collect($writes)->keyBy(fn (array $write): string => $write['tags']['type']);
        $this->assertSame([
            'pktsin' => '100',
            'pktsout' => '200',
            'bytesin' => '1000',
            'bytesout' => '2000',
            'totconns' => '500',
            'curconns' => '15',
            'dropped' => '3',
        ], $byType['virtual_server']['fields']);
        $this->assertSame(['totconns' => '400', 'curconns' => '12', 'failed' => '4'], $byType['pool']['fields']);
        $this->assertSame(['totconns' => '250', 'curconns' => '7', 'failed' => '2', 'dropped' => '1'], $byType['pool_member']['fields']);
        $this->assertSame(['totconns' => '300', 'curconns' => '9', 'failed' => '1'], $byType['real_server']['fields']);

        $this->assertSame(3, Eventlog::where('device_id', $device->device_id)->where('type', 'loadbalancer')->count());
    }

    public function testNetscalerDiscoveryAndPollingHandleFullNamesIpv6StatusesAndMetrics(): void
    {
        $os = $this->os('netscaler');
        $device = $os->getDevice();
        $module = new Loadbalancers;

        $this->fakeSnmp([
            'vsvrFullName' => [
                'NS-ROOT-MIB::vsvrFullName.3.118.115.49' => 'long-partner-api.example.com-ssl',
                'NS-ROOT-MIB::vsvrName.3.118.115.49' => 'INhashedname1234567890123456789',
                'NS-ROOT-MIB::vsvrIpAddress.3.118.115.49' => '198.51.100.10',
                'NS-ROOT-MIB::vsvrIp6Address.3.118.115.49' => '00 00 00 00 00 00 00 00 00 00 00 00 00 00 00 00',
                'NS-ROOT-MIB::vsvrPort.3.118.115.49' => '443',
                'NS-ROOT-MIB::vsvrType.3.118.115.49' => '14',
                'NS-ROOT-MIB::vsvrState.3.118.115.49' => '7',
                'NS-ROOT-MIB::vsvrCurClntConnections.3.118.115.49' => '18',
                'NS-ROOT-MIB::vsvrCurSrvrConnections.3.118.115.49' => '4',
                'NS-ROOT-MIB::vsvrRequestRate.3.118.115.49' => '12',
                'NS-ROOT-MIB::vsvrRxBytesRate.3.118.115.49' => '248',
                'NS-ROOT-MIB::vsvrTxBytesRate.3.118.115.49' => '188',
                'NS-ROOT-MIB::vsvrFullName.3.118.115.50' => 'ipv6-vs',
                'NS-ROOT-MIB::vsvrIpAddress.3.118.115.50' => '0.0.0.0',
                'NS-ROOT-MIB::vsvrIp6Address.3.118.115.50' => '20 01 0D B8 00 00 00 00 00 00 00 00 00 00 00 01',
                'NS-ROOT-MIB::vsvrPort.3.118.115.50' => '0',
                'NS-ROOT-MIB::vsvrType.3.118.115.50' => '0',
                'NS-ROOT-MIB::vsvrState.3.118.115.50' => '4',
                'NS-ROOT-MIB::vsvrFullName.3.118.115.51' => 'non-addressable-vs',
                'NS-ROOT-MIB::vsvrIpAddress.3.118.115.51' => '0.0.0.0',
                'NS-ROOT-MIB::vsvrIp6Address.3.118.115.51' => '00 00 00 00 00 00 00 00 00 00 00 00 00 00 00 00',
                'NS-ROOT-MIB::vsvrPort.3.118.115.51' => '0',
                'NS-ROOT-MIB::vsvrType.3.118.115.51' => '2',
                'NS-ROOT-MIB::vsvrState.3.118.115.51' => '1',
            ],
        ]);

        $this->assertTrue($module->shouldDiscover($os));
        $module->discover($os);
        $this->assertTrue($module->shouldPoll($os));

        $vservers = $device->loadbalancers()->where('type', LoadBalancerType::VirtualServer)->get()->keyBy('name');
        $this->assertCount(3, $vservers);

        $ssl = $vservers['long-partner-api.example.com-ssl'];
        $this->assertSame('198.51.100.10', $ssl->address);
        $this->assertSame(443, $ssl->port);
        $this->assertSame(LoadBalancerStatus::Ok, $ssl->status);
        $this->assertNull($ssl->status_message);
        $this->assertSame('ssl', $ssl->extra('protocol'));
        $this->assertSame(18, $ssl->extra('clients'));
        $this->assertSame(248, $ssl->extra('bps_in'));

        $ipv6 = $vservers['ipv6-vs'];
        $this->assertSame('2001:db8::1', $ipv6->address);
        $this->assertNull($ipv6->port);
        $this->assertSame(LoadBalancerStatus::Disabled, $ipv6->status);
        $this->assertSame('Out of Service', $ipv6->status_message);
        $this->assertSame('http', $ipv6->extra('protocol'));

        $nonAddr = $vservers['non-addressable-vs'];
        $this->assertNull($nonAddr->address);
        $this->assertSame(LoadBalancerStatus::Error, $nonAddr->status);
        $this->assertSame('Down', $nonAddr->status_message);

        $this->fakeSnmp([
            'vsvrState' => [
                'NS-ROOT-MIB::vsvrState.3.118.115.49' => '3',
                'NS-ROOT-MIB::vsvrCurClntConnections.3.118.115.49' => '25',
                'NS-ROOT-MIB::vsvrCurSrvrConnections.3.118.115.49' => '6',
                'NS-ROOT-MIB::vsvrSurgeCount.3.118.115.49' => '2',
                'NS-ROOT-MIB::vsvrTotalRequests.3.118.115.49' => '1000',
                'NS-ROOT-MIB::vsvrTotalRequestBytes.3.118.115.49' => '50000',
                'NS-ROOT-MIB::vsvrTotalResponses.3.118.115.49' => '995',
                'NS-ROOT-MIB::vsvrTotalResponseBytes.3.118.115.49' => '200000',
                'NS-ROOT-MIB::vsvrTotalPktsRecvd.3.118.115.49' => '300',
                'NS-ROOT-MIB::vsvrTotalPktsSent.3.118.115.49' => '450',
                'NS-ROOT-MIB::vsvrTotalSynsRecvd.3.118.115.49' => '120',
                'NS-ROOT-MIB::vsvrTotMiss.3.118.115.49' => '5',
                'NS-ROOT-MIB::vsvrTotHits.3.118.115.49' => '995',
                'NS-ROOT-MIB::vsvrTotSpillOvers.3.118.115.49' => '1',
                'NS-ROOT-MIB::vsvrTotalClients.3.118.115.49' => '110',
                'NS-ROOT-MIB::vsvrRequestRate.3.118.115.49' => '40',
                'NS-ROOT-MIB::vsvrRxBytesRate.3.118.115.49' => '512',
                'NS-ROOT-MIB::vsvrTxBytesRate.3.118.115.49' => '1024',
            ],
        ]);

        $writes = [];
        $module->poll($os, $this->collectWrites($writes));

        $ssl->refresh();
        $this->assertSame(LoadBalancerStatus::Warning, $ssl->status);
        $this->assertSame('Busy', $ssl->status_message);
        $this->assertSame('ssl', $ssl->extra('protocol'));
        $this->assertSame(25, $ssl->extra('clients'));
        $this->assertSame(40, $ssl->extra('req_rate'));
        $this->assertSame(512, $ssl->extra('bps_in'));
        $this->assertSame(1024, $ssl->extra('bps_out'));

        $this->assertCount(1, $writes);
        $this->assertSame('loadbalancer', $writes[0]['measurement']);
        $this->assertSame([
            'pktsin' => '300',
            'pktsout' => '450',
            'bytesin' => '50000',
            'bytesout' => '200000',
            'totconns' => '110',
            'curconns' => '25',
            'srvrconns' => '6',
            'surge' => '2',
            'requests' => '1000',
            'responses' => '995',
            'syns' => '120',
            'hits' => '995',
            'misses' => '5',
            'spillovers' => '1',
        ], $writes[0]['fields']);

        $event = Eventlog::where('device_id', $device->device_id)
            ->where('type', 'loadbalancer')
            ->sole();
        $this->assertSame("Virtual Server 'long-partner-api.example.com-ssl' is now: Busy", $event->message);
        $this->assertSame(Severity::Warning, $event->severity);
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
     * @param  list<array{measurement: string, fields: array<string, mixed>, tags: array<string, mixed>, metric: mixed}>  $writes
     */
    private function collectWrites(array &$writes): WriteInterface
    {
        $store = Mockery::mock(DatastoreContract::class);
        $store->shouldReceive('write')->andReturnUsing(function (string $measurement, array $fields, array $tags, array $meta) use (&$writes): void {
            $this->assertSame(
                array_keys($fields),
                array_map(fn (string $ds): string => explode(':', $ds)[1], $meta['rrd_def']->getArguments()),
            );
            $writes[] = [
                'measurement' => $measurement,
                'fields' => $fields,
                'tags' => $tags,
                'metric' => $meta['metric'],
            ];
        });

        return new Datastore([$store]);
    }
}
