<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use SnmpQuery;

class Acos extends OS implements LoadBalancerDiscovery, LoadBalancerPolling
{
    public function discoverLoadBalancers(): Collection
    {
        return collect()
            ->concat($this->discoverVirtualServers())
            ->concat($this->discoverVirtualServerPorts())
            ->concat($this->discoverServiceGroups())
            ->concat($this->discoverServiceGroupMembers())
            ->concat($this->discoverRealServers())
            ->values();
    }

    public function pollLoadBalancers(Collection $loadbalancers, WriteInterface $datastore): void
    {
        $byType = $loadbalancers->groupBy(fn (Loadbalancer $lb): string => $lb->type->value);

        if ($byType->has(LoadBalancerType::VirtualServer->value)) {
            $this->pollVirtualServers($byType->get(LoadBalancerType::VirtualServer->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::VirtualService->value)) {
            $this->pollVirtualServerPorts($byType->get(LoadBalancerType::VirtualService->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::Pool->value)) {
            $this->pollServiceGroups($byType->get(LoadBalancerType::Pool->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::PoolMember->value)) {
            $this->pollServiceGroupMembers($byType->get(LoadBalancerType::PoolMember->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::RealServer->value)) {
            $this->pollRealServers($byType->get(LoadBalancerType::RealServer->value), $datastore);
        }
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverVirtualServers(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axVirtualServerStatAddress',
            'A10-AX-MIB::axVirtualServerStatName',
            'A10-AX-MIB::axVirtualServerStatStatus',
            'A10-AX-MIB::axVirtualServerStatDisplayStatus',
        ])->throwIfConnectionError()->valuesByIndex();

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['A10-AX-MIB::axVirtualServerStatAddress'])) {
                continue;
            }

            $displayStatus = $row['A10-AX-MIB::axVirtualServerStatDisplayStatus'] ?? null;
            $status = $this->virtualServerStatus($row['A10-AX-MIB::axVirtualServerStatStatus'] ?? null, $displayStatus);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::VirtualServer,
                'lb_index' => (string) $index,
                'name' => (string) ($row['A10-AX-MIB::axVirtualServerStatName'] ?? ''),
                'address' => (string) $row['A10-AX-MIB::axVirtualServerStatAddress'],
                'extra' => $displayStatus !== null ? ['display_status' => (int) $displayStatus] : null,
            ], $status);
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverVirtualServerPorts(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axVirtualServerPortStatAddress',
            'A10-AX-MIB::axVirtualServerStatPortType',
            'A10-AX-MIB::axVirtualServerStatPortNum',
            'A10-AX-MIB::axVirtualServerPortStatName',
            'A10-AX-MIB::axVirtualServerStatPortStatus',
        ])->throwIfConnectionError()->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        $cfgRows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axVirtualServerPortName',
            'A10-AX-MIB::axVirtualServerPortType',
            'A10-AX-MIB::axVirtualServerPortNum',
            'A10-AX-MIB::axVirtualServerPortEnabled',
            'A10-AX-MIB::axVirtualServerPortServiceGroup',
        ])->throwIfConnectionError()->valuesByIndex();

        $cfgByKey = [];
        foreach ($cfgRows as $cfg) {
            $key = ($cfg['A10-AX-MIB::axVirtualServerPortName'] ?? '') . '|'
                . ($cfg['A10-AX-MIB::axVirtualServerPortType'] ?? '') . '|'
                . ($cfg['A10-AX-MIB::axVirtualServerPortNum'] ?? '');
            $cfgByKey[$key] = $cfg;
        }

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['A10-AX-MIB::axVirtualServerPortStatAddress'])) {
                continue;
            }

            $vsName = (string) ($row['A10-AX-MIB::axVirtualServerPortStatName'] ?? '');
            $portType = $row['A10-AX-MIB::axVirtualServerStatPortType'] ?? '';
            $portNum = $row['A10-AX-MIB::axVirtualServerStatPortNum'] ?? '';
            $cfg = $cfgByKey["$vsName|$portType|$portNum"] ?? [];
            $serviceGroup = (string) ($cfg['A10-AX-MIB::axVirtualServerPortServiceGroup'] ?? '');

            $extra = array_filter([
                'vs_name' => $vsName !== '' ? $vsName : null,
                'port_type' => $portType !== '' ? (int) $portType : null,
                'enabled' => isset($cfg['A10-AX-MIB::axVirtualServerPortEnabled']) ? (int) $cfg['A10-AX-MIB::axVirtualServerPortEnabled'] : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::VirtualService,
                'lb_index' => (string) $index,
                'name' => "$vsName:$portNum",
                'address' => (string) $row['A10-AX-MIB::axVirtualServerPortStatAddress'],
                'port' => $portNum !== '' ? (int) $portNum : null,
                'pool' => $serviceGroup !== '' ? $serviceGroup : null,
                'extra' => $extra !== [] ? $extra : null,
            ], $this->virtualServerPortStatus($row['A10-AX-MIB::axVirtualServerStatPortStatus'] ?? null));
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverServiceGroups(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupStatName',
            'A10-AX-MIB::axServiceGroupStatDisplayStatus',
        ])->throwIfConnectionError()->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        $cfgRows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupName',
            'A10-AX-MIB::axServiceGroupType',
            'A10-AX-MIB::axServiceGroupLbAlgorithm',
        ])->throwIfConnectionError()->valuesByIndex();

        $cfgByName = [];
        foreach ($cfgRows as $cfg) {
            if (isset($cfg['A10-AX-MIB::axServiceGroupName'])) {
                $cfgByName[$cfg['A10-AX-MIB::axServiceGroupName']] = $cfg;
            }
        }

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['A10-AX-MIB::axServiceGroupStatName'])) {
                continue;
            }

            $name = (string) $row['A10-AX-MIB::axServiceGroupStatName'];
            $cfg = $cfgByName[$name] ?? [];

            $extra = array_filter([
                'group_type' => isset($cfg['A10-AX-MIB::axServiceGroupType']) ? (int) $cfg['A10-AX-MIB::axServiceGroupType'] : null,
                'lb_algorithm' => isset($cfg['A10-AX-MIB::axServiceGroupLbAlgorithm']) ? (int) $cfg['A10-AX-MIB::axServiceGroupLbAlgorithm'] : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::Pool,
                'lb_index' => (string) $index,
                'name' => $name,
                'extra' => $extra !== [] ? $extra : null,
            ], $this->serviceGroupStatus($row['A10-AX-MIB::axServiceGroupStatDisplayStatus'] ?? null));
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverServiceGroupMembers(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupMemberStatName',
            'A10-AX-MIB::axServiceGroupMemberStatAddrType',
            'A10-AX-MIB::axServerNameInServiceGroupMemberStat',
            'A10-AX-MIB::axServerPortNumInServiceGroupMemberStat',
            'A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat',
        ])->throwIfConnectionError()->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        $cfgRows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupNameInMember',
            'A10-AX-MIB::axServiceGroupMemberAddrType',
            'A10-AX-MIB::axServerNameInServiceGroupMember',
            'A10-AX-MIB::axServerPortNumInServiceGroupMember',
            'A10-AX-MIB::axServerPortPriorityInServiceGroupMember',
        ])->throwIfConnectionError()->valuesByIndex();

        $cfgByKey = [];
        foreach ($cfgRows as $cfg) {
            $key = ($cfg['A10-AX-MIB::axServiceGroupNameInMember'] ?? '') . '|'
                . ($cfg['A10-AX-MIB::axServiceGroupMemberAddrType'] ?? '') . '|'
                . ($cfg['A10-AX-MIB::axServerNameInServiceGroupMember'] ?? '') . '|'
                . ($cfg['A10-AX-MIB::axServerPortNumInServiceGroupMember'] ?? '');
            $cfgByKey[$key] = $cfg;
        }

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['A10-AX-MIB::axServiceGroupMemberStatName'])) {
                continue;
            }

            $poolName = (string) $row['A10-AX-MIB::axServiceGroupMemberStatName'];
            $addrType = $row['A10-AX-MIB::axServiceGroupMemberStatAddrType'] ?? '';
            $serverName = (string) ($row['A10-AX-MIB::axServerNameInServiceGroupMemberStat'] ?? '');
            $portNum = $row['A10-AX-MIB::axServerPortNumInServiceGroupMemberStat'] ?? '';
            $cfg = $cfgByKey["$poolName|$addrType|$serverName|$portNum"] ?? [];
            $priority = $cfg['A10-AX-MIB::axServerPortPriorityInServiceGroupMember'] ?? null;

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::PoolMember,
                'lb_index' => (string) $index,
                'name' => $serverName,
                'port' => $portNum !== '' ? (int) $portNum : null,
                'pool' => $poolName,
                'extra' => $priority !== null ? ['priority' => (int) $priority] : null,
            ], $this->memberOrServerStatus($row['A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat'] ?? null, 'Pool Member'));
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverRealServers(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServerStatAddress',
            'A10-AX-MIB::axServerStatName',
            'A10-AX-MIB::axServerStatServerStatus',
        ])->throwIfConnectionError()->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        $cfgRows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServerName',
            'A10-AX-MIB::axServerEnabledState',
            'A10-AX-MIB::axServerHealthMonitor',
        ])->throwIfConnectionError()->valuesByIndex();

        // axServerWeight(7) is present on newer ACOS versions but missing from A10-AX-MIB
        $weights = SnmpQuery::numericIndex()
            ->walk('A10-AX-MIB::axServerEntry.7')
            ->throwIfConnectionError()
            ->pluck('A10-AX-MIB::axServerEntry\.7');

        $cfgByName = [];
        foreach ($cfgRows as $cfgIndex => $cfg) {
            if (isset($cfg['A10-AX-MIB::axServerName'])) {
                $cfg['weight'] = $weights[$cfgIndex] ?? null;
                $cfgByName[$cfg['A10-AX-MIB::axServerName']] = $cfg;
            }
        }

        $discovered = [];
        foreach ($rows as $index => $row) {
            if (! isset($row['A10-AX-MIB::axServerStatAddress'])) {
                continue;
            }

            $name = (string) ($row['A10-AX-MIB::axServerStatName'] ?? '');
            $cfg = $cfgByName[$name] ?? [];
            $healthMonitor = (string) ($cfg['A10-AX-MIB::axServerHealthMonitor'] ?? '');

            $extra = array_filter([
                'health_monitor' => $healthMonitor !== '' ? $healthMonitor : null,
                'enabled' => isset($cfg['A10-AX-MIB::axServerEnabledState']) ? (int) $cfg['A10-AX-MIB::axServerEnabledState'] : null,
                'weight' => isset($cfg['weight']) && $cfg['weight'] !== '' ? (int) $cfg['weight'] : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::RealServer,
                'lb_index' => (string) $index,
                'name' => $name,
                'address' => (string) $row['A10-AX-MIB::axServerStatAddress'],
                'extra' => $extra !== [] ? $extra : null,
            ], $this->memberOrServerStatus($row['A10-AX-MIB::axServerStatServerStatus'] ?? null, 'Real Server'));
        }

        return $discovered;
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollVirtualServers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axVirtualServerStatPktsIn',
            'A10-AX-MIB::axVirtualServerStatBytesIn',
            'A10-AX-MIB::axVirtualServerStatPktsOut',
            'A10-AX-MIB::axVirtualServerStatBytesOut',
            'A10-AX-MIB::axVirtualServerStatTotConns',
            'A10-AX-MIB::axVirtualServerStatCurConns',
            'A10-AX-MIB::axVirtualServerStatStatus',
            'A10-AX-MIB::axVirtualServerStatDisplayStatus',
            'A10-AX-MIB::axVirtualServerStatTotalL7Reqs',
            'A10-AX-MIB::axVirtualServerStatTotalCurrL7Reqs',
            'A10-AX-MIB::axVirtualServerStatTotalSuccL7Reqs',
            'A10-AX-MIB::axVirtualServerStatPeakConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = $this->trafficRrdDefinition();

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['A10-AX-MIB::axVirtualServerStatDisplayStatus'])) {
                $item->extra = ['display_status' => (int) $row['A10-AX-MIB::axVirtualServerStatDisplayStatus']];
            }

            $this->applyStatus($item, $this->virtualServerStatus(
                $row['A10-AX-MIB::axVirtualServerStatStatus'] ?? null,
                $row['A10-AX-MIB::axVirtualServerStatDisplayStatus'] ?? null,
            ));

            $hash = $item->hash();
            $this->writeMetric($datastore, 'acos-slb-vs', $item->name, $hash, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axVirtualServerStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axVirtualServerStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axVirtualServerStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axVirtualServerStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axVirtualServerStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axVirtualServerStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axVirtualServerStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, 'acos-slb-vs', $item->name, $hash, [
                'l7reqs' => $row['A10-AX-MIB::axVirtualServerStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axVirtualServerStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axVirtualServerStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollVirtualServerPorts(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axVirtualServerStatPortStatus',
            'A10-AX-MIB::axVirtualServerPortStatPktsIn',
            'A10-AX-MIB::axVirtualServerPortStatBytesIn',
            'A10-AX-MIB::axVirtualServerPortStatPktsOut',
            'A10-AX-MIB::axVirtualServerPortStatBytesOut',
            'A10-AX-MIB::axVirtualServerPortStatTotConns',
            'A10-AX-MIB::axVirtualServerPortStatCurConns',
            'A10-AX-MIB::axVirtualServerPortStatTotalL7Reqs',
            'A10-AX-MIB::axVirtualServerPortStatTotalCurrL7Reqs',
            'A10-AX-MIB::axVirtualServerPortStatTotalSuccL7Reqs',
            'A10-AX-MIB::axVirtualServerPortStatPeakConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = $this->trafficRrdDefinition();

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->virtualServerPortStatus(
                $row['A10-AX-MIB::axVirtualServerStatPortStatus'] ?? null,
            ));

            $hash = $item->hash();
            $this->writeMetric($datastore, 'acos-slb-vport', $item->name, $hash, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axVirtualServerPortStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axVirtualServerPortStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axVirtualServerPortStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axVirtualServerPortStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axVirtualServerPortStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axVirtualServerPortStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axVirtualServerPortStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, 'acos-slb-vport', $item->name, $hash, [
                'l7reqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollServiceGroups(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupStatPktsIn',
            'A10-AX-MIB::axServiceGroupStatBytesIn',
            'A10-AX-MIB::axServiceGroupStatPktsOut',
            'A10-AX-MIB::axServiceGroupStatBytesOut',
            'A10-AX-MIB::axServiceGroupStatTotConns',
            'A10-AX-MIB::axServiceGroupStatCurConns',
            'A10-AX-MIB::axServiceGroupStatDisplayStatus',
            'A10-AX-MIB::axServiceGroupStatTotalL7Reqs',
            'A10-AX-MIB::axServiceGroupStatTotalCurrL7Reqs',
            'A10-AX-MIB::axServiceGroupStatTotalSuccL7Reqs',
            'A10-AX-MIB::axServiceGroupStatPeakConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = $this->trafficRrdDefinition();

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->serviceGroupStatus(
                $row['A10-AX-MIB::axServiceGroupStatDisplayStatus'] ?? null,
            ));

            $hash = $item->hash();
            $this->writeMetric($datastore, 'acos-slb-pool', $item->name, $hash, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axServiceGroupStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axServiceGroupStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axServiceGroupStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axServiceGroupStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axServiceGroupStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axServiceGroupStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axServiceGroupStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, 'acos-slb-pool', $item->name, $hash, [
                'l7reqs' => $row['A10-AX-MIB::axServiceGroupStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axServiceGroupStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axServiceGroupStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollServiceGroupMembers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServiceGroupMemberStatPktsIn',
            'A10-AX-MIB::axServiceGroupMemberStatBytesIn',
            'A10-AX-MIB::axServiceGroupMemberStatPktsOut',
            'A10-AX-MIB::axServiceGroupMemberStatBytesOut',
            'A10-AX-MIB::axServiceGroupMemberStatTotConns',
            'A10-AX-MIB::axServiceGroupMemberStatCurConns',
            'A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat',
            'A10-AX-MIB::axServiceGroupMemberStatResponseTime',
            'A10-AX-MIB::axServiceGroupMemberStatPeakConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = $this->trafficRrdDefinition()
            ->addDataset('responsetime', 'GAUGE', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->memberOrServerStatus(
                $row['A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat'] ?? null,
                'Pool Member',
            ));

            $label = "{$item->name}:{$item->port}";
            $this->writeMetric($datastore, 'acos-slb-member', $label, $item->hash(), $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axServiceGroupMemberStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axServiceGroupMemberStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axServiceGroupMemberStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axServiceGroupMemberStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axServiceGroupMemberStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axServiceGroupMemberStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axServiceGroupMemberStatPeakConns'] ?? null,
                'responsetime' => $row['A10-AX-MIB::axServiceGroupMemberStatResponseTime'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollRealServers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'A10-AX-MIB::axServerStatServerPktsIn',
            'A10-AX-MIB::axServerStatServerBytesIn',
            'A10-AX-MIB::axServerStatServerPktsOut',
            'A10-AX-MIB::axServerStatServerBytesOut',
            'A10-AX-MIB::axServerStatServerTotalConns',
            'A10-AX-MIB::axServerStatServerCurConns',
            'A10-AX-MIB::axServerStatServerStatus',
            'A10-AX-MIB::axServerStatServerTotalL7Reqs',
            'A10-AX-MIB::axServerStatServerTotalCurrL7Reqs',
            'A10-AX-MIB::axServerStatServerTotalSuccL7Reqs',
            'A10-AX-MIB::axServerStatServerPeakConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = $this->trafficRrdDefinition();

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->memberOrServerStatus(
                $row['A10-AX-MIB::axServerStatServerStatus'] ?? null,
                'Real Server',
            ));

            $hash = $item->hash();
            $this->writeMetric($datastore, 'acos-slb-server', $item->name, $hash, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axServerStatServerPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axServerStatServerPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axServerStatServerBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axServerStatServerBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axServerStatServerTotalConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axServerStatServerCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axServerStatServerPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, 'acos-slb-server', $item->name, $hash, [
                'l7reqs' => $row['A10-AX-MIB::axServerStatServerTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axServerStatServerTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axServerStatServerTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    private function trafficRrdDefinition(): RrdDefinition
    {
        return RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('pktsout', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesout', 'COUNTER', 0)
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0)
            ->addDataset('peakconns', 'GAUGE', 0);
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
    ): void {
        $datastore->write($legacyType, $fields, [
            'type' => $legacyType,
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => [$legacyType, $label, $hash],
            'rrd_def' => $rrdDef,
        ]);
    }

    /**
     * @param  array<string, scalar|null>  $fields
     */
    private function writeL7Metric(
        WriteInterface $datastore,
        string $legacyType,
        string $label,
        string $hash,
        array $fields,
    ): void {
        $rrdDef = RrdDefinition::make()
            ->addDataset('l7reqs', 'COUNTER', 0)
            ->addDataset('l7succreqs', 'COUNTER', 0)
            ->addDataset('l7currreqs', 'GAUGE', 0);

        $datastore->write("$legacyType-l7", $fields, [
            'type' => "$legacyType-l7",
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => [$legacyType, 'l7', $label, $hash],
            'rrd_def' => $rrdDef,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array{LoadBalancerStatus, string|null}|null  $statusResult
     */
    private function makeLoadbalancer(array $attributes, ?array $statusResult): Loadbalancer
    {
        if ($statusResult !== null) {
            [$attributes['status'], $attributes['status_message']] = $statusResult;
        }

        return new Loadbalancer($attributes);
    }

    /**
     * @param  array{LoadBalancerStatus, string|null}|null  $statusResult
     */
    private function applyStatus(Loadbalancer $item, ?array $statusResult): void
    {
        if ($statusResult === null) {
            return;
        }

        [$item->status, $item->status_message] = $statusResult;
    }

    /**
     * axVirtualServerStatStatus: 1=up, 2=down, 3=disabled; displayStatus: 3=partialUp.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function virtualServerStatus(?string $status, ?string $displayStatus): ?array
    {
        if ($status === null) {
            return null;
        }
        if ((int) $status === 2) {
            return [LoadBalancerStatus::Error, 'Virtual Server is Down'];
        }
        if ((int) $status === 3) {
            return [LoadBalancerStatus::Disabled, 'Virtual Server is Disabled'];
        }
        if ($displayStatus !== null && (int) $displayStatus === 3) {
            return [LoadBalancerStatus::Warning, 'Virtual Server is partially up'];
        }

        return [LoadBalancerStatus::Ok, null];
    }

    /**
     * axVirtualServerStatPortStatus: 1=up, 2=down, 3=disabled.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function virtualServerPortStatus(?string $status): ?array
    {
        if ($status === null) {
            return null;
        }

        return match ((int) $status) {
            2 => [LoadBalancerStatus::Error, 'Virtual Server Port is Down'],
            3 => [LoadBalancerStatus::Disabled, 'Virtual Server Port is Disabled'],
            default => [LoadBalancerStatus::Ok, null],
        };
    }

    /**
     * axServiceGroupStatDisplayStatus: 1=AllUp, 2=FunctionalUp, 3=PartialUp, 4=Stopped.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function serviceGroupStatus(?string $displayStatus): ?array
    {
        if ($displayStatus === null) {
            return null;
        }

        return match ((int) $displayStatus) {
            4 => [LoadBalancerStatus::Error, 'Service Group is Stopped (no members up)'],
            3 => [LoadBalancerStatus::Warning, 'Service Group is only Partially Up'],
            default => [LoadBalancerStatus::Ok, null],
        };
    }

    /**
     * axServerPortStatusInServiceGroupMemberStat / axServerStatServerStatus: 0=disabled, 1=up, 2=down.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function memberOrServerStatus(?string $status, string $label): ?array
    {
        if ($status === null) {
            return null;
        }

        return match ((int) $status) {
            2 => [LoadBalancerStatus::Error, "$label is Down"],
            0 => [LoadBalancerStatus::Disabled, "$label is Disabled"],
            default => [LoadBalancerStatus::Ok, null],
        };
    }
}
