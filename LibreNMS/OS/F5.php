<?php

/**
 * F5.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Loadbalancer;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\OS;
use LibreNMS\Ports\IfMibParser;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\IP;
use SnmpQuery;

class F5 extends OS implements LoadBalancerDiscovery, LoadBalancerPolling, OSPolling
{
    private const int CERT_WARNING_DAYS = 30;
    private const int CERT_CRITICAL_DAYS = 10;

    /** ltmPoolMinUpMemberAction values */
    private const array POOL_ACTIONS = [
        0 => 'Unused',
        1 => 'Reboot',
        2 => 'Restart',
        3 => 'Failover',
        4 => 'Failover and Restart',
        5 => 'Go Active',
        6 => 'None',
    ];

    public function discoverLoadBalancers(): Collection
    {
        return collect()
            ->concat($this->discoverCertificates())
            ->concat($this->discoverVirtualServers())
            ->concat($this->discoverBandwidthControllers())
            ->concat($this->discoverPoolsAndMembers())
            ->concat($this->discoverGtm())
            ->values();
    }

    public function pollLoadBalancers(Collection $loadbalancers, WriteInterface $datastore): void
    {
        $byType = $loadbalancers->groupBy(fn (Loadbalancer $lb): string => $lb->type->value);

        if ($byType->has(LoadBalancerType::Certificate->value)) {
            $this->pollCertificates($byType->get(LoadBalancerType::Certificate->value));
        }
        if ($byType->has(LoadBalancerType::BandwidthController->value)) {
            $this->pollBandwidthControllers($byType->get(LoadBalancerType::BandwidthController->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::VirtualServer->value)) {
            $this->pollVirtualServers($byType->get(LoadBalancerType::VirtualServer->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::Pool->value)) {
            $this->pollPools($byType->get(LoadBalancerType::Pool->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::PoolMember->value)) {
            $this->pollPoolMembers($byType->get(LoadBalancerType::PoolMember->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::WideIp->value)) {
            $this->pollGtmWideIps($byType->get(LoadBalancerType::WideIp->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::GslbPool->value)) {
            $this->pollGtmPools($byType->get(LoadBalancerType::GslbPool->value), $datastore);
        }
    }

    public function pollOS(DataStorageInterface $datastore): void
    {
        $metadata = [
            'F5-BIGIP-APM-MIB::apmAccessStatCurrentActiveSessions.0' => [
                'dataset' => 'sessions',
                'type' => 'GAUGE',
                'name' => 'bigip_apm_sessions',
            ],
            'F5-BIGIP-SYSTEM-MIB::sysStatClientTotConns.0' => [
                'dataset' => 'ClientTotConns',
                'type' => 'COUNTER',
                'name' => 'bigip_system_client_connection_rate',
            ],
            'F5-BIGIP-SYSTEM-MIB::sysStatServerTotConns.0' => [
                'dataset' => 'ServerTotConns',
                'type' => 'COUNTER',
                'name' => 'bigip_system_server_connection_rate',
            ],
            'F5-BIGIP-SYSTEM-MIB::sysStatClientCurConns.0' => [
                'dataset' => 'ClientCurConns',
                'type' => 'GAUGE',
                'name' => 'bigip_system_client_concurrent_connections',
            ],
            'F5-BIGIP-SYSTEM-MIB::sysStatServerCurConns.0' => [
                'dataset' => 'ServerCurConns',
                'type' => 'GAUGE',
                'name' => 'bigip_system_server_concurrent_connections',
            ],
        ];

        // fetch data
        $data = SnmpQuery::get(array_keys($metadata) + [
            'F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotNativeConns.0',
            'F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotCompatConns.0',
        ])->values();

        // connections
        foreach ($metadata as $key => $info) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                $rrd_def = RrdDefinition::make()->addDataset($info['dataset'], $info['type'], 0);
                $fields = [
                    $info['dataset'] => $data[$key],
                ];
                $tags = ['rrd_def' => $rrd_def];
                $datastore->put($this->getDeviceArray(), $info['name'], $tags, $fields);
                $this->enableGraph($info['name']);
            }
        }

        // SSL TPS
        if (isset($data['F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotNativeConns.0'], $data['F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotCompatConns.0'])) {
            $rrd_def = RrdDefinition::make()
                ->addDataset('TotNativeConns', 'COUNTER', 0)
                ->addDataset('TotCompatConns', 'COUNTER', 0);
            $fields = [
                'TotNativeConns' => $data['F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotNativeConns.0'],
                'TotCompatConns' => $data['F5-BIGIP-SYSTEM-MIB::sysClientsslStatTotCompatConns.0'],
            ];
            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'bigip_system_tps', $tags, $fields);
            $this->enableGraph('bigip_system_tps');
        }
    }

    protected function modifyPortData(array $ports): array
    {
        $version = $this->getDevice()->version ?? '';
        if (version_compare($version, '11.2.0', '<') || version_compare($version, '11.7', '>=')) {
            return $ports;
        }
        $interfaces = SnmpQuery::enumStrings()
            ->walk('F5-BIGIP-SYSTEM-MIB::sysIfxStat')->throwIfFailed()->valuesByIndex();
        foreach ($ports as &$port) {
            $name = $port['ifDescr'] ?? '';
            $port = IfMibParser::map($interfaces[$name] ?? $interfaces['"' . $name . '"'] ?? [], [
                'ifName' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatName',
                'ifHighSpeed' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHighSpeed',
                'ifHCInOctets' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcInOctets',
                'ifHCOutOctets' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcOutOctets',
                'ifHCInUcastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcInUcastPkts',
                'ifHCOutUcastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcOutUcastPkts',
                'ifHCInMulticastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcInMulticastPkts',
                'ifHCOutMulticastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcOutMulticastPkts',
                'ifHCInBroadcastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcInBroadcastPkts',
                'ifHCOutBroadcastPkts' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatHcOutBroadcastPkts',
                'ifConnectorPresent' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatConnectorPresent',
                'ifAlias' => 'F5-BIGIP-SYSTEM-MIB::sysIfxStatAlias',
            ]) + $port;
        }

        return $ports;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverCertificates(): array
    {
        $certs = SnmpQuery::walk('F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate')
            ->throwIfConnectionError()
            ->table(1);

        $discovered = [];
        foreach ($certs as $name => $row) {
            if (! is_array($row) || ! isset($row['F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate'])) {
                continue;
            }

            $expiresAt = (int) $row['F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate'];
            $daysLeft = $this->certificateDaysLeft($expiresAt);
            [$status, $message] = $this->certificateStatus($daysLeft);

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::Certificate,
                'lb_index' => (string) $name,
                'name' => (string) $name,
                'status' => $status,
                'status_message' => $message,
                'extra' => [
                    'expires_at' => $expiresAt,
                    'days_left' => $daysLeft,
                ],
            ]);
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverVirtualServers(): array
    {
        $rows = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-LOCAL-MIB::ltmVirtualServName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServPort',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool',
            'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState',
            'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason',
        ])->throwIfConnectionError()->valuesByIndex($rows);

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['F5-BIGIP-LOCAL-MIB::ltmVirtualServName'])) {
                continue;
            }

            $state = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'] ?? '');
            [$status, $message] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason'] ?? ''));
            $pool = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool'] ?? '');
            $port = $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServPort'] ?? null;

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::VirtualServer,
                'lb_index' => (string) $index,
                'name' => (string) $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServName'],
                'status' => $status,
                'status_message' => $message,
                'address' => $this->parseIp($row['F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr'] ?? null),
                'port' => $port !== null && $port !== '' ? (int) $port : null,
                'pool' => $pool !== '' ? $pool : null,
            ]);
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverBandwidthControllers(): array
    {
        $rows = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatName'])) {
                continue;
            }

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::BandwidthController,
                'lb_index' => (string) $index,
                'name' => (string) $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatName'],
                'status' => LoadBalancerStatus::Ok,
            ]);
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverPoolsAndMembers(): array
    {
        $pools = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-LOCAL-MIB::ltmPoolName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        if ($pools === []) {
            return [];
        }

        SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmPoolLbMode',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction',
            'F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMonitorRule',
        ])->throwIfConnectionError()->valuesByIndex($pools);

        $discovered = [];
        foreach ($pools as $index => $row) {
            if (! isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolName'])) {
                continue;
            }

            $minUp = (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers'] ?? 0);
            $currentUp = (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt'] ?? 0);
            $minUpAction = (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction'] ?? 0);
            [$status, $message] = $this->poolStatus($currentUp, $minUp, $minUpAction);

            $extra = [
                'monitor' => (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMonitorRule'] ?? ''),
                'active_members' => $currentUp,
                'minimum_members' => $minUp,
                'min_up_enabled' => (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable'] ?? 0),
                'pool_down_action' => self::POOL_ACTIONS[$minUpAction] ?? '',
                'lb_mode' => (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolLbMode'] ?? 0),
            ];

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::Pool,
                'lb_index' => (string) $index,
                'name' => (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolName'],
                'status' => $status,
                'status_message' => $message,
                'extra' => $extra,
            ]);
        }

        $members = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        if ($members !== []) {
            SnmpQuery::numericIndex()->walk([
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberAddr',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPort',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberRatio',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberWeight',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberPriority',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMemberNodeName',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState',
                'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason',
            ])->throwIfConnectionError()->valuesByIndex($members);

            foreach ($members as $index => $row) {
                if (! isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName'])) {
                    continue;
                }

                $poolName = (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName'];
                $nodeName = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberNodeName'] ?? '');
                $state = (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'] ?? 0);
                $available = (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'] ?? 0);
                [$status, $message] = $this->poolMemberStatus($available, $state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason'] ?? ''));
                $port = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPort'] ?? null;

                $discovered[] = new Loadbalancer([
                    'type' => LoadBalancerType::PoolMember,
                    'lb_index' => (string) $index,
                    'name' => $nodeName !== '' ? $nodeName : $poolName,
                    'status' => $status,
                    'status_message' => $message,
                    'address' => $this->parseIp($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberAddr'] ?? null),
                    'port' => $port !== null && $port !== '' ? (int) $port : null,
                    'pool' => $poolName,
                    'extra' => [
                        'ratio' => (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberRatio'] ?? 0),
                        'weight' => (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberWeight'] ?? 0),
                        'priority' => (int) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPriority'] ?? 0),
                    ],
                ]);
            }
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverGtm(): array
    {
        $provisionLevel = SnmpQuery::get('F5-BIGIP-SYSTEM-MIB::sysModuleAllocationProvisionLevel.3.103.116.109')
            ->throwIfConnectionError()
            ->value();

        // 1 = none (not provisioned)
        if ((int) $provisionLevel <= 1) {
            return [];
        }

        $discovered = [];

        $wideIps = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason',
        ])->throwIfConnectionError()->valuesByIndex();

        foreach ($wideIps as $index => $row) {
            if (! isset($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName'])) {
                continue;
            }

            $state = (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'] ?? '');
            [$status, $message] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason'] ?? ''));

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::WideIp,
                'lb_index' => (string) $index,
                'name' => (string) $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName'],
                'status' => $status,
                'status_message' => $message,
            ]);
        }

        $gtmPools = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-GLOBAL-MIB::gtmPoolStatName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        foreach ($gtmPools as $index => $row) {
            if (! isset($row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatName'])) {
                continue;
            }

            $discovered[] = new Loadbalancer([
                'type' => LoadBalancerType::GslbPool,
                'lb_index' => (string) $index,
                'name' => (string) $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatName'],
                'status' => LoadBalancerStatus::Ok,
            ]);
        }

        return $discovered;
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollCertificates(Collection $items): void
    {
        $certs = SnmpQuery::walk('F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate')
            ->throwIfConnectionError()
            ->table(1);

        foreach ($items as $item) {
            $raw = $certs[$item->lb_index]['F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate'] ?? null;
            if ($raw === null) {
                continue;
            }

            $expiresAt = (int) $raw;
            $daysLeft = $this->certificateDaysLeft($expiresAt);
            [$status, $message] = $this->certificateStatus($daysLeft);

            $item->status = $status;
            $item->status_message = $message;
            $item->extra = [
                'expires_at' => $expiresAt,
                'days_left' => $daysLeft,
            ];
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollBandwidthControllers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatPacketsIn',
            'F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesIn',
            'F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesDropped',
            'F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesPassed',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesdropped', 'COUNTER', 0)
            ->addDataset('bytespassed', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->writeMetric($datastore, 'f5-ltm-bwc', $item->name, $item->hash(), $rrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatPacketsIn'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesIn'] ?? null,
                'bytesdropped' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesDropped'] ?? null,
                'bytespassed' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesPassed'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollVirtualServers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsIn',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsOut',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesIn',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesOut',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientTotConns',
            'F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientCurConns',
            'F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState',
            'F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason',
        ])->throwIfConnectionError()->valuesByIndex();

        $trafficRrdDef = RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('pktsout', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesout', 'COUNTER', 0)
            ->addDataset('totconns', 'COUNTER', 0);

        $currConnsRrdDef = RrdDefinition::make()
            ->addDataset('currconns', 'GAUGE', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'])) {
                [$status, $message] = $this->availabilityStatus(
                    (string) $row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'],
                    (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason'] ?? ''),
                );
                $item->status = $status;
                $item->status_message = $message;
            }

            $hash = $item->hash();
            $this->writeMetric($datastore, 'f5-ltm-vs', $item->name, $hash, $trafficRrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsIn'] ?? null,
                'pktsout' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsOut'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesIn'] ?? null,
                'bytesout' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesOut'] ?? null,
                'totconns' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientTotConns'] ?? null,
            ]);

            $this->writeMetric($datastore, 'f5-ltm-vs', $item->name, $hash, $currConnsRrdDef, [
                'currconns' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientCurConns'] ?? null,
            ], 'currconns');
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollPools(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction',
            'F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('minup', 'GAUGE', 0)
            ->addDataset('currup', 'GAUGE', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $minUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers'] ?? null;
            $currentUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt'] ?? null;
            $minUpAction = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction'] ?? null;

            $extra = $item->extra ?? [];
            if ($currentUp !== null) {
                $extra['active_members'] = (int) $currentUp;
            }
            if ($minUp !== null) {
                $extra['minimum_members'] = (int) $minUp;
            }
            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable'])) {
                $extra['min_up_enabled'] = (int) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable'];
            }
            if ($minUpAction !== null) {
                $extra['pool_down_action'] = self::POOL_ACTIONS[(int) $minUpAction] ?? '';
            }
            $item->extra = $extra;

            if ($minUp !== null && $currentUp !== null) {
                [$status, $message] = $this->poolStatus((int) $currentUp, (int) $minUp, (int) ($minUpAction ?? 0));
                $item->status = $status;
                $item->status_message = $message;
            }

            $this->writeMetric($datastore, 'f5-ltm-pool', $item->name, $item->hash(), $rrdDef, [
                'minup' => $minUp,
                'currup' => $currentUp,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollPoolMembers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsIn',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsOut',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesIn',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesOut',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerTotConns',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerCurConns',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState',
            'F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason',
        ])->throwIfConnectionError()->valuesByIndex();

        $trafficRrdDef = RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('pktsout', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesout', 'COUNTER', 0)
            ->addDataset('totconns', 'COUNTER', 0);

        $currConnsRrdDef = RrdDefinition::make()
            ->addDataset('currconns', 'GAUGE', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'], $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'])) {
                [$status, $message] = $this->poolMemberStatus(
                    (int) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'],
                    (int) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'],
                    (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason'] ?? ''),
                );
                $item->status = $status;
                $item->status_message = $message;
            }

            // Legacy RRD files for pool members use the pool name as the label segment
            $rrdLabel = (string) ($item->pool ?: $item->name);
            $hash = $item->hash();

            $this->writeMetric($datastore, 'f5-ltm-poolmember', $rrdLabel, $hash, $trafficRrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsIn'] ?? null,
                'pktsout' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsOut'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesIn'] ?? null,
                'bytesout' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesOut'] ?? null,
                'totconns' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerTotConns'] ?? null,
            ]);

            $this->writeMetric($datastore, 'f5-ltm-poolmember', $rrdLabel, $hash, $currConnsRrdDef, [
                'currconns' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerCurConns'] ?? null,
            ], 'currconns');
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollGtmWideIps(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatRequests',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatResolutions',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatDropped',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState',
            'F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('requests', 'COUNTER', 0)
            ->addDataset('resolved', 'COUNTER', 0)
            ->addDataset('dropped', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'])) {
                [$status, $message] = $this->availabilityStatus(
                    (string) $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'],
                    (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason'] ?? ''),
                );
                $item->status = $status;
                $item->status_message = $message;
            }

            $this->writeMetric($datastore, 'f5-gtm-wide', $item->name, $item->hash(), $rrdDef, [
                'requests' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatRequests'] ?? null,
                'resolved' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatResolutions'] ?? null,
                'dropped' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatDropped'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollGtmPools(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-GLOBAL-MIB::gtmPoolStatPreferred',
            'F5-BIGIP-GLOBAL-MIB::gtmPoolStatDropped',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('resolved', 'COUNTER', 0)
            ->addDataset('dropped', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->writeMetric($datastore, 'f5-gtm-pool', $item->name, $item->hash(), $rrdDef, [
                'resolved' => $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatPreferred'] ?? null,
                'dropped' => $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatDropped'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, scalar|null>  $fields
     */
    private function writeMetric(
        WriteInterface $datastore,
        string $legacyType,
        string $label,
        string $hash,
        RrdDefinition $rrdDef,
        array $fields,
        ?string $suffix = null,
    ): void {
        $rrdName = $suffix !== null ? [$legacyType, $label, $hash, $suffix] : [$legacyType, $label, $hash];

        $datastore->write($legacyType, $fields, [
            'type' => $legacyType,
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => $rrdName,
            'rrd_def' => $rrdDef,
        ]);
    }

    private function certificateDaysLeft(int $expirationTimestamp): int
    {
        return intdiv($expirationTimestamp - Carbon::now()->getTimestamp(), 86400);
    }

    /**
     * @return array{LoadBalancerStatus, string|null}
     */
    private function certificateStatus(int $daysLeft): array
    {
        if ($daysLeft <= 0) {
            return [LoadBalancerStatus::Error, 'CRITICAL: Certificate is expired!'];
        }
        if ($daysLeft <= self::CERT_CRITICAL_DAYS) {
            return [LoadBalancerStatus::Error, "CRITICAL: Certificate is about to expire in $daysLeft days!"];
        }
        if ($daysLeft <= self::CERT_WARNING_DAYS) {
            return [LoadBalancerStatus::Warning, "WARNING: Certificate is about to expire in $daysLeft days!"];
        }

        return [LoadBalancerStatus::Ok, null];
    }

    /**
     * Map F5 availability state (0=None, 1=Green, 2=Yellow, 3=Red, 4=Blue) to status and message.
     *
     * @return array{LoadBalancerStatus, string|null}
     */
    private function availabilityStatus(string $state, string $reason): array
    {
        return match ((int) $state) {
            2 => [LoadBalancerStatus::Warning, $reason !== '' ? $reason : null],
            3 => [LoadBalancerStatus::Error, $reason !== '' ? $reason : null],
            default => [LoadBalancerStatus::Ok, null],
        };
    }

    /**
     * @return array{LoadBalancerStatus, string|null}
     */
    private function poolStatus(int $currentUp, int $minUp, int $minUpAction): array
    {
        if ($currentUp < $minUp) {
            return [LoadBalancerStatus::Error, 'Minimum Pool Members not met. Action taken: ' . (self::POOL_ACTIONS[$minUpAction] ?? '')];
        }

        return [LoadBalancerStatus::Ok, null];
    }

    /**
     * @return array{LoadBalancerStatus, string|null}
     */
    private function poolMemberStatus(int $available, int $state, string $reason): array
    {
        if ($available === 1 && $state === 3) {
            return [LoadBalancerStatus::Warning, 'Pool Member is Down: ' . $reason];
        }

        return [LoadBalancerStatus::Ok, null];
    }

    /**
     * Strip 4-byte F5 route-domain suffix from IPv4z/IPv6z hex addresses before parsing.
     */
    private function parseIp(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $hex = str_replace([' ', ':', '"'], '', $raw);
        if (ctype_xdigit($hex) && in_array(strlen($hex), [16, 40], true)) {
            $raw = substr($hex, 0, strlen($hex) - 8);
        } elseif (strlen($raw) === 8 && preg_match('/[^0-9a-fA-F.: ]/', $raw)) {
            $raw = substr($raw, 0, 4);
        }

        $ip = IP::fromHexString($raw, true);

        return $ip !== null ? (string) $ip : null;
    }
}
