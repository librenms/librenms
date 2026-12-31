<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Component;
use App\Models\Eventlog;
use Illuminate\Support\Collection;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use SnmpQuery;

class Acos extends OS implements LoadBalancerDiscovery, LoadBalancerPolling
{
    public static function loadBalancerTypes(): array
    {
        return [
            'acos-slb-vs',
            'acos-slb-vport',
            'acos-slb-pool',
            'acos-slb-member',
            'acos-slb-server',
        ];
    }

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

    public function pollLoadBalancers(Collection $components, WriteInterface $datastore): void
    {
        $byType = $components->groupBy('type');

        if ($byType->has('acos-slb-vs')) {
            $this->pollVirtualServers($byType->get('acos-slb-vs'), $datastore);
        }
        if ($byType->has('acos-slb-vport')) {
            $this->pollVirtualServerPorts($byType->get('acos-slb-vport'), $datastore);
        }
        if ($byType->has('acos-slb-pool')) {
            $this->pollServiceGroups($byType->get('acos-slb-pool'), $datastore);
        }
        if ($byType->has('acos-slb-member')) {
            $this->pollServiceGroupMembers($byType->get('acos-slb-member'), $datastore);
        }
        if ($byType->has('acos-slb-server')) {
            $this->pollRealServers($byType->get('acos-slb-server'), $datastore);
        }
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $status = $this->virtualServerStatus(
                $row['A10-AX-MIB::axVirtualServerStatStatus'] ?? null,
                $row['A10-AX-MIB::axVirtualServerStatDisplayStatus'] ?? null,
            );

            $discovered[] = $this->makeComponent('acos-slb-vs', (string) ($row['A10-AX-MIB::axVirtualServerStatName'] ?? ''), [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'address' => $row['A10-AX-MIB::axVirtualServerStatAddress'],
                'displaystatus' => $row['A10-AX-MIB::axVirtualServerStatDisplayStatus'] ?? null,
            ], $status);
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $name = (string) ($row['A10-AX-MIB::axVirtualServerPortStatName'] ?? '');
            $portType = $row['A10-AX-MIB::axVirtualServerStatPortType'] ?? '';
            $portNum = $row['A10-AX-MIB::axVirtualServerStatPortNum'] ?? '';
            $cfg = $cfgByKey["$name|$portType|$portNum"] ?? [];

            $discovered[] = $this->makeComponent('acos-slb-vport', "$name:$portNum", [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'vsname' => $name,
                'address' => $row['A10-AX-MIB::axVirtualServerPortStatAddress'],
                'port' => $portNum,
                'porttype' => $portType,
                'servicegroup' => $cfg['A10-AX-MIB::axVirtualServerPortServiceGroup'] ?? null,
                'enabled' => $cfg['A10-AX-MIB::axVirtualServerPortEnabled'] ?? null,
            ], $this->virtualServerPortStatus($row['A10-AX-MIB::axVirtualServerStatPortStatus'] ?? null));
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $name = (string) $row['A10-AX-MIB::axServiceGroupStatName'];
            $cfg = $cfgByName[$name] ?? [];

            $discovered[] = $this->makeComponent('acos-slb-pool', $name, [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'grouptype' => $cfg['A10-AX-MIB::axServiceGroupType'] ?? null,
                'lbalgorithm' => $cfg['A10-AX-MIB::axServiceGroupLbAlgorithm'] ?? null,
            ], $this->serviceGroupStatus($row['A10-AX-MIB::axServiceGroupStatDisplayStatus'] ?? null));
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $poolName = (string) $row['A10-AX-MIB::axServiceGroupMemberStatName'];
            $addrType = $row['A10-AX-MIB::axServiceGroupMemberStatAddrType'] ?? '';
            $serverName = (string) ($row['A10-AX-MIB::axServerNameInServiceGroupMemberStat'] ?? '');
            $portNum = $row['A10-AX-MIB::axServerPortNumInServiceGroupMemberStat'] ?? '';
            $cfg = $cfgByKey["$poolName|$addrType|$serverName|$portNum"] ?? [];

            $discovered[] = $this->makeComponent('acos-slb-member', "$serverName:$portNum", [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'poolname' => $poolName,
                'servername' => $serverName,
                'port' => $portNum,
                'priority' => $cfg['A10-AX-MIB::axServerPortPriorityInServiceGroupMember'] ?? null,
            ], $this->memberOrServerStatus($row['A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat'] ?? null, 'Pool Member'));
        }

        return $discovered;
    }

    /**
     * @return list<Component>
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

            $uid = (string) $index;
            $name = (string) ($row['A10-AX-MIB::axServerStatName'] ?? '');
            $cfg = $cfgByName[$name] ?? [];

            $discovered[] = $this->makeComponent('acos-slb-server', $name, [
                'UID' => $uid,
                'hash' => hash('crc32', $uid),
                'address' => $row['A10-AX-MIB::axServerStatAddress'],
                'enabledstate' => $cfg['A10-AX-MIB::axServerEnabledState'] ?? null,
                'healthmonitor' => $cfg['A10-AX-MIB::axServerHealthMonitor'] ?? null,
                'weight' => $cfg['weight'] ?? null,
            ], $this->memberOrServerStatus($row['A10-AX-MIB::axServerStatServerStatus'] ?? null, 'Real Server'));
        }

        return $discovered;
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollVirtualServers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            if (isset($row['A10-AX-MIB::axVirtualServerStatDisplayStatus'])) {
                $component->setPref('displaystatus', $row['A10-AX-MIB::axVirtualServerStatDisplayStatus']);
            }

            $this->applyPolledStatus($component, $this->virtualServerStatus(
                $row['A10-AX-MIB::axVirtualServerStatStatus'] ?? null,
                $row['A10-AX-MIB::axVirtualServerStatDisplayStatus'] ?? null,
            ));

            $this->writeMetric($datastore, $component, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axVirtualServerStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axVirtualServerStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axVirtualServerStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axVirtualServerStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axVirtualServerStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axVirtualServerStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axVirtualServerStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, $component, [
                'l7reqs' => $row['A10-AX-MIB::axVirtualServerStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axVirtualServerStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axVirtualServerStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollVirtualServerPorts(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyPolledStatus($component, $this->virtualServerPortStatus(
                $row['A10-AX-MIB::axVirtualServerStatPortStatus'] ?? null,
            ));

            $this->writeMetric($datastore, $component, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axVirtualServerPortStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axVirtualServerPortStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axVirtualServerPortStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axVirtualServerPortStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axVirtualServerPortStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axVirtualServerPortStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axVirtualServerPortStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, $component, [
                'l7reqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axVirtualServerPortStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollServiceGroups(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyPolledStatus($component, $this->serviceGroupStatus(
                $row['A10-AX-MIB::axServiceGroupStatDisplayStatus'] ?? null,
            ));

            $this->writeMetric($datastore, $component, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axServiceGroupStatPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axServiceGroupStatPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axServiceGroupStatBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axServiceGroupStatBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axServiceGroupStatTotConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axServiceGroupStatCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axServiceGroupStatPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, $component, [
                'l7reqs' => $row['A10-AX-MIB::axServiceGroupStatTotalL7Reqs'] ?? null,
                'l7succreqs' => $row['A10-AX-MIB::axServiceGroupStatTotalSuccL7Reqs'] ?? null,
                'l7currreqs' => $row['A10-AX-MIB::axServiceGroupStatTotalCurrL7Reqs'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Component>  $components
     */
    private function pollServiceGroupMembers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyPolledStatus($component, $this->memberOrServerStatus(
                $row['A10-AX-MIB::axServerPortStatusInServiceGroupMemberStat'] ?? null,
                'Pool Member',
            ));

            $this->writeMetric($datastore, $component, $rrdDef, [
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
     * @param  Collection<int, Component>  $components
     */
    private function pollRealServers(Collection $components, WriteInterface $datastore): void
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

        foreach ($components as $component) {
            $row = $rows[(string) $component->getPref('UID')] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyPolledStatus($component, $this->memberOrServerStatus(
                $row['A10-AX-MIB::axServerStatServerStatus'] ?? null,
                'Real Server',
            ));

            $this->writeMetric($datastore, $component, $rrdDef, [
                'pktsin' => $row['A10-AX-MIB::axServerStatServerPktsIn'] ?? null,
                'pktsout' => $row['A10-AX-MIB::axServerStatServerPktsOut'] ?? null,
                'bytesin' => $row['A10-AX-MIB::axServerStatServerBytesIn'] ?? null,
                'bytesout' => $row['A10-AX-MIB::axServerStatServerBytesOut'] ?? null,
                'totconns' => $row['A10-AX-MIB::axServerStatServerTotalConns'] ?? null,
                'curconns' => $row['A10-AX-MIB::axServerStatServerCurConns'] ?? null,
                'peakconns' => $row['A10-AX-MIB::axServerStatServerPeakConns'] ?? null,
            ]);

            $this->writeL7Metric($datastore, $component, [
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
    private function writeMetric(WriteInterface $datastore, Component $component, RrdDefinition $rrdDef, array $fields): void
    {
        $type = (string) $component->type;
        $label = (string) $component->label;
        $hash = (string) $component->getPref('hash');

        $datastore->write($type, $fields, [
            'type' => $type,
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => [$type, $label, $hash],
            'rrd_def' => $rrdDef,
        ]);
    }

    /**
     * @param  array<string, scalar|null>  $fields
     */
    private function writeL7Metric(WriteInterface $datastore, Component $component, array $fields): void
    {
        $type = (string) $component->type;
        $label = (string) $component->label;
        $hash = (string) $component->getPref('hash');

        $rrdDef = RrdDefinition::make()
            ->addDataset('l7reqs', 'COUNTER', 0)
            ->addDataset('l7succreqs', 'COUNTER', 0)
            ->addDataset('l7currreqs', 'GAUGE', 0);

        $datastore->write("$type-l7", $fields, [
            'type' => "$type-l7",
            'hash' => $hash,
            'label' => $label,
        ], [
            'rrd_name' => [$type, 'l7', $label, $hash],
            'rrd_def' => $rrdDef,
        ]);
    }

    /**
     * @param  array<string, mixed>  $prefs
     * @param  array{int, string}|null  $statusResult
     */
    private function makeComponent(string $type, string $label, array $prefs, ?array $statusResult): Component
    {
        $attributes = [
            'type' => $type,
            'label' => $label,
        ];
        if ($statusResult !== null) {
            [$attributes['status'], $attributes['error']] = $statusResult;
        }

        $component = new Component($attributes);
        $component->setPrefs($prefs);

        return $component;
    }

    /**
     * @param  array{int, string}|null  $statusResult
     */
    private function applyPolledStatus(Component $component, ?array $statusResult): void
    {
        if ($statusResult === null) {
            return;
        }

        $oldStatus = (int) $component->status;
        [$newStatus, $error] = $statusResult;
        $component->status = $newStatus;
        $component->error = $error;

        if ($oldStatus === $newStatus) {
            return;
        }

        $what = match ($component->type) {
            'acos-slb-vs' => "Virtual Server '{$component->label}' ({$component->getPref('address', '')})",
            'acos-slb-vport' => "Virtual Service '{$component->label}'",
            'acos-slb-pool' => "Service Group '{$component->label}'",
            'acos-slb-member' => "Pool Member '{$component->getPref('servername', '')}:{$component->getPref('port', '')}' in Service Group '{$component->getPref('poolname', '')}'",
            'acos-slb-server' => "Real Server '{$component->label}' ({$component->getPref('address', '')})",
            default => "Component '{$component->label}'",
        };

        $severity = match ($newStatus) {
            2 => Severity::Error,
            1 => Severity::Warning,
            default => Severity::Ok,
        };
        $state = $newStatus === 0 ? 'Ok' : $error;

        Eventlog::log("Component $component->id: $what is now: $state", $this->getDeviceId(), 'acos-slb', $severity, $component->id);
    }

    /**
     * axVirtualServerStatStatus: 1=up, 2=down, 3=disabled; displayStatus: 3=partialUp.
     *
     * @return array{int, string}|null
     */
    private function virtualServerStatus(?string $status, ?string $displayStatus): ?array
    {
        if ($status === null) {
            return null;
        }
        if ((int) $status === 2) {
            return [2, 'Virtual Server is Down'];
        }
        if ((int) $status === 3) {
            return [1, 'Virtual Server is Disabled'];
        }
        if ($displayStatus !== null && (int) $displayStatus === 3) {
            return [1, 'Virtual Server is partially up'];
        }

        return [0, ''];
    }

    /**
     * axVirtualServerStatPortStatus: 1=up, 2=down, 3=disabled.
     *
     * @return array{int, string}|null
     */
    private function virtualServerPortStatus(?string $status): ?array
    {
        if ($status === null) {
            return null;
        }

        return match ((int) $status) {
            2 => [2, 'Virtual Server Port is Down'],
            3 => [1, 'Virtual Server Port is Disabled'],
            default => [0, ''],
        };
    }

    /**
     * axServiceGroupStatDisplayStatus: 1=AllUp, 2=FunctionalUp, 3=PartialUp, 4=Stopped.
     *
     * @return array{int, string}|null
     */
    private function serviceGroupStatus(?string $displayStatus): ?array
    {
        if ($displayStatus === null) {
            return null;
        }

        return match ((int) $displayStatus) {
            4 => [2, 'Service Group is Stopped (no members up)'],
            3 => [1, 'Service Group is only Partially Up'],
            default => [0, ''],
        };
    }

    /**
     * axServerPortStatusInServiceGroupMemberStat / axServerStatServerStatus: 0=disabled, 1=up, 2=down.
     *
     * @return array{int, string}|null
     */
    private function memberOrServerStatus(?string $status, string $label): ?array
    {
        if ($status === null) {
            return null;
        }

        return match ((int) $status) {
            2 => [2, "$label is Down"],
            0 => [1, "$label is Disabled"],
            default => [0, ''],
        };
    }
}
