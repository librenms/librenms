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

use App\Models\Component;
use Carbon\Carbon;
use Illuminate\Support\Collection;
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

    public static function loadBalancerTypes(): array
    {
        return [
            'f5-cert',
            'f5-ltm-vs',
            'f5-ltm-bwc',
            'f5-ltm-pool',
            'f5-ltm-poolmember',
            'f5-gtm-wide',
            'f5-gtm-pool',
            'bigip',
            'loadbalancers',
        ];
    }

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

    public function pollLoadBalancers(Collection $components, WriteInterface $datastore): void
    {
        $byType = $components->groupBy('type');

        if ($byType->has('f5-cert')) {
            $this->pollCertificates($byType->get('f5-cert'));
        }
        if ($byType->has('f5-ltm-bwc')) {
            $this->pollBandwidthControllers($byType->get('f5-ltm-bwc'), $datastore);
        }
        if ($byType->has('f5-ltm-vs')) {
            $this->pollVirtualServers($byType->get('f5-ltm-vs'), $datastore);
        }
        if ($byType->has('f5-ltm-pool')) {
            $this->pollPools($byType->get('f5-ltm-pool'), $datastore);
        }
        if ($byType->has('f5-ltm-poolmember')) {
            $this->pollPoolMembers($byType->get('f5-ltm-poolmember'), $datastore);
        }
        if ($byType->has('f5-gtm-wide')) {
            $this->pollGtmWideIps($byType->get('f5-gtm-wide'), $datastore);
        }
        if ($byType->has('f5-gtm-pool')) {
            $this->pollGtmPools($byType->get('f5-gtm-pool'), $datastore);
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
     * @return list<Component>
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

            $raw = (string) $row['F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate'];
            $daysLeft = $this->certificateDaysLeft((int) $raw);
            [$status, $error] = $this->certificateStatus($daysLeft);

            $uid = (string) $name;
            $discovered[] = $this->makeComponent('f5-cert', $uid, [
                'UID' => $uid,
                'raw' => $raw,
                'daysLeft' => $daysLeft,
                'hash' => hash('crc32', $uid),
            ], $status, $error);
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $state = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'] ?? '');
            [$status, $error] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason'] ?? ''));

            $discovered[] = $this->makeComponent('f5-ltm-vs', (string) $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServName'], [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'IP' => $this->parseIp($row['F5-BIGIP-LOCAL-MIB::ltmVirtualServAddr'] ?? null),
                'port' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServPort'] ?? '',
                'pool' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServDefaultPool'] ?? '',
                'state' => $state,
            ], $status, $error);
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $discovered[] = $this->makeComponent('f5-ltm-bwc', (string) $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatName'], [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
            ]);
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $minUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers'] ?? '0';
            $currentUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt'] ?? '0';
            $minUpAction = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction'] ?? '0';
            [$status, $error] = $this->poolStatus((int) $currentUp, (int) $minUp, (int) $minUpAction);

            $discovered[] = $this->makeComponent('f5-ltm-pool', (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolName'], [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'mode' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolLbMode'] ?? '',
                'minup' => $minUp,
                'minupstatus' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable'] ?? '',
                'currentup' => $currentUp,
                'minupaction' => $minUpAction,
                'monitor' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMonitorRule'] ?? '',
            ], $status, $error);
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

                $uid = (string) $index;
                $state = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'] ?? '');
                $available = (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'] ?? '');
                [$status, $error] = $this->poolMemberStatus((int) $available, (int) $state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason'] ?? ''));

                $discovered[] = $this->makeComponent('f5-ltm-poolmember', (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPoolName'], [
                    'UID' => $uid,
                    'hash' => hash('crc32', $uid),
                    'IP' => $this->parseIp($row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberAddr'] ?? null),
                    'port' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPort'] ?? '',
                    'ratio' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberRatio'] ?? '',
                    'weight' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberWeight'] ?? '',
                    'priority' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberPriority'] ?? '',
                    'state' => $state,
                    'available' => $available,
                    'nodename' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberNodeName'] ?? '',
                ], $status, $error);
            }
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $state = (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'] ?? '');
            [$status, $error] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason'] ?? ''));

            $discovered[] = $this->makeComponent('f5-gtm-wide', (string) $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusName'], [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'state' => $state,
            ], $status, $error);
        }

        $gtmPools = SnmpQuery::numericIndex()
            ->walk('F5-BIGIP-GLOBAL-MIB::gtmPoolStatName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        foreach ($gtmPools as $index => $row) {
            if (! isset($row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatName'])) {
                continue;
            }

            $uid = (string) $index;
            $discovered[] = $this->makeComponent('f5-gtm-pool', (string) $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatName'], [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
            ]);
        }

        return $discovered;
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollCertificates(Collection $components): void
    {
        $certs = SnmpQuery::walk('F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate')
            ->throwIfConnectionError()
            ->table(1);

        foreach ($components as $component) {
            $uid = (string) $component->getPref('UID');
            $raw = $certs[$uid]['F5-BIGIP-SYSTEM-MIB::sysCertificateFileObjectExpirationDate'] ?? null;
            if ($raw === null) {
                continue;
            }

            $daysLeft = $this->certificateDaysLeft((int) $raw);
            [$status, $error] = $this->certificateStatus($daysLeft);

            $component->setPref('daysLeft', $daysLeft);
            $component->setPref('raw', (string) $raw);
            $component->status = $status;
            $component->error = $error;
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollBandwidthControllers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->writeComponentMetric($datastore, $component, $rrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatPacketsIn'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesIn'] ?? null,
                'bytesdropped' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesDropped'] ?? null,
                'bytespassed' => $row['F5-BIGIP-LOCAL-MIB::ltmBwcPolicyStatBytesPassed'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollVirtualServers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'])) {
                $state = (string) $row['F5-BIGIP-LOCAL-MIB::ltmVsStatusAvailState'];
                [$status, $error] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmVsStatusDetailReason'] ?? ''));
                $component->setPref('state', $state);
                $component->status = $status;
                $component->error = $error;
            }

            $this->writeComponentMetric($datastore, $component, $trafficRrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsIn'] ?? null,
                'pktsout' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientPktsOut'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesIn'] ?? null,
                'bytesout' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientBytesOut'] ?? null,
                'totconns' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientTotConns'] ?? null,
            ]);

            $this->writeComponentMetric($datastore, $component, $currConnsRrdDef, [
                'currconns' => $row['F5-BIGIP-LOCAL-MIB::ltmVirtualServStatClientCurConns'] ?? null,
            ], 'currconns');
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollPools(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $minUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembers'] ?? null;
            $currentUp = $row['F5-BIGIP-LOCAL-MIB::ltmPoolActiveMemberCnt'] ?? null;
            $minUpAction = $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMemberAction'] ?? null;

            if ($minUp !== null) {
                $component->setPref('minup', $minUp);
            }
            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable'])) {
                $component->setPref('minupstatus', $row['F5-BIGIP-LOCAL-MIB::ltmPoolMinUpMembersEnable']);
            }
            if ($currentUp !== null) {
                $component->setPref('currentup', $currentUp);
            }
            if ($minUpAction !== null) {
                $component->setPref('minupaction', $minUpAction);
            }

            if ($minUp !== null && $currentUp !== null) {
                [$status, $error] = $this->poolStatus((int) $currentUp, (int) $minUp, (int) ($minUpAction ?? 0));
                $component->status = $status;
                $component->error = $error;
            }

            $this->writeComponentMetric($datastore, $component, $rrdDef, [
                'minup' => $minUp,
                'currup' => $currentUp,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollPoolMembers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'], $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'])) {
                $state = (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusAvailState'];
                $available = (string) $row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusEnabledState'];
                [$status, $error] = $this->poolMemberStatus((int) $available, (int) $state, (string) ($row['F5-BIGIP-LOCAL-MIB::ltmPoolMbrStatusDetailReason'] ?? ''));
                $component->setPref('state', $state);
                $component->setPref('available', $available);
                $component->status = $status;
                $component->error = $error;
            }

            $this->writeComponentMetric($datastore, $component, $trafficRrdDef, [
                'pktsin' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsIn'] ?? null,
                'pktsout' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerPktsOut'] ?? null,
                'bytesin' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesIn'] ?? null,
                'bytesout' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerBytesOut'] ?? null,
                'totconns' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerTotConns'] ?? null,
            ]);

            $this->writeComponentMetric($datastore, $component, $currConnsRrdDef, [
                'currconns' => $row['F5-BIGIP-LOCAL-MIB::ltmPoolMemberStatServerCurConns'] ?? null,
            ], 'currconns');
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollGtmWideIps(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'])) {
                $state = (string) $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusAvailState'];
                [$status, $error] = $this->availabilityStatus($state, (string) ($row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatusDetailReason'] ?? ''));
                $component->setPref('state', $state);
                $component->status = $status;
                $component->error = $error;
            }

            $this->writeComponentMetric($datastore, $component, $rrdDef, [
                'requests' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatRequests'] ?? null,
                'resolved' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatResolutions'] ?? null,
                'dropped' => $row['F5-BIGIP-GLOBAL-MIB::gtmWideipStatDropped'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollGtmPools(Collection $components, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'F5-BIGIP-GLOBAL-MIB::gtmPoolStatPreferred',
            'F5-BIGIP-GLOBAL-MIB::gtmPoolStatDropped',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('resolved', 'COUNTER', 0)
            ->addDataset('dropped', 'COUNTER', 0);

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->writeComponentMetric($datastore, $component, $rrdDef, [
                'resolved' => $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatPreferred'] ?? null,
                'dropped' => $row['F5-BIGIP-GLOBAL-MIB::gtmPoolStatDropped'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, scalar|null>  $fields
     */
    private function writeComponentMetric(
        WriteInterface $datastore,
        Component $component,
        RrdDefinition $rrdDef,
        array $fields,
        ?string $suffix = null,
    ): void {
        $type = (string) $component->type;
        $label = (string) $component->label;
        $hash = (string) $component->getPref('hash');
        $rrdName = $suffix !== null ? [$type, $label, $hash, $suffix] : [$type, $label, $hash];

        $datastore->write($type, $fields, [
            'type' => $type,
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => $rrdName,
            'rrd_def' => $rrdDef,
        ]);
    }

    /**
     * @param  array<string, mixed>  $prefs
     */
    private function makeComponent(string $type, string $label, array $prefs, ?int $status = null, ?string $error = null): Component
    {
        $attributes = [
            'type' => $type,
            'label' => $label,
        ];
        if ($status !== null) {
            $attributes['status'] = $status;
        }
        if ($error !== null) {
            $attributes['error'] = $error;
        }

        $component = new Component($attributes);
        $component->setPrefs($prefs);

        return $component;
    }

    private function certificateDaysLeft(int $expirationTimestamp): int
    {
        return intdiv($expirationTimestamp - Carbon::now()->getTimestamp(), 86400);
    }

    /**
     * @return array{int, string}
     */
    private function certificateStatus(int $daysLeft): array
    {
        if ($daysLeft <= 0) {
            return [2, 'CRITICAL: Certificate is expired!'];
        }
        if ($daysLeft <= self::CERT_CRITICAL_DAYS) {
            return [2, "CRITICAL: Certificate is about to expire in $daysLeft days!"];
        }
        if ($daysLeft <= self::CERT_WARNING_DAYS) {
            return [1, "WARNING: Certificate is about to expire in $daysLeft days!"];
        }

        return [0, ''];
    }

    /**
     * Map F5 availability state (0=None, 1=Green, 2=Yellow, 3=Red, 4=Blue) to component status and error.
     *
     * @return array{int, string}
     */
    private function availabilityStatus(string $state, string $reason): array
    {
        return match ((int) $state) {
            2 => [1, $reason],
            3 => [2, $reason],
            default => [0, ''],
        };
    }

    /**
     * @return array{int, string}
     */
    private function poolStatus(int $currentUp, int $minUp, int $minUpAction): array
    {
        if ($currentUp < $minUp) {
            return [2, 'Minimum Pool Members not met. Action taken: ' . (self::POOL_ACTIONS[$minUpAction] ?? '')];
        }

        return [0, ''];
    }

    /**
     * @return array{int, string}
     */
    private function poolMemberStatus(int $available, int $state, string $reason): array
    {
        if ($available === 1 && $state === 3) {
            return [1, 'Pool Member is Down: ' . $reason];
        }

        return [0, ''];
    }

    /**
     * Strip 4-byte F5 route-domain suffix from IPv4z/IPv6z hex addresses before parsing.
     */
    private function parseIp(?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        $hex = str_replace([' ', ':', '"'], '', $raw);
        if (ctype_xdigit($hex) && in_array(strlen($hex), [16, 40], true)) {
            $raw = substr($hex, 0, strlen($hex) - 8);
        } elseif (strlen($raw) === 8 && preg_match('/[^0-9a-fA-F.: ]/', $raw)) {
            $raw = substr($raw, 0, 4);
        }

        return (string) IP::fromHexString($raw, true);
    }
}
