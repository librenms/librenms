<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Models\Loadbalancer;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\OS\Shared\Cisco;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\IP;
use LibreNMS\Util\Oid;
use SnmpQuery;

class Acsw extends Cisco implements LoadBalancerDiscovery, LoadBalancerPolling
{
    /** SlbPredictor values (CISCO-SLB-MIB) */
    private const array PREDICTORS = [
        1 => 'Round Robin',
        2 => 'Least Connections',
        3 => 'IP Hash',
        4 => 'Source IP Hash',
        5 => 'Destination IP Hash',
        6 => 'URL Hash',
        7 => 'Forward',
        8 => 'Least Loaded',
        9 => 'HTTP Cookie Hash',
        10 => 'HTTP Header Hash',
        11 => 'Layer 4 Payload Hash',
        12 => 'Response Time',
        13 => 'Least Bandwidth',
        14 => 'HTTP Content Hash',
    ];

    /** SlbVirtualServState labels (CISCO-SLB-MIB) */
    private const array VSERVER_STATES = [
        1 => 'Out of Service',
        2 => 'In Service',
        3 => 'Standby',
        4 => 'Real Server Not Operational',
        5 => 'Standby (Real Server Not Operational)',
        6 => 'Testing Real Server',
        7 => 'Out of Memory',
    ];

    /** SlbRealServerState labels (CISCO-SLB-MIB) */
    private const array RSERVER_STATES = [
        1 => 'Out of Service',
        2 => 'In Service',
        3 => 'Failed',
        4 => 'Ready to Test',
        5 => 'Testing',
        6 => 'Max Connections Throttled',
        7 => 'Max Clients Throttled',
        8 => 'DFP Throttled',
        9 => 'Probe Failed',
        10 => 'Probe Testing',
        11 => 'Operational Wait',
        12 => 'Test Wait',
        13 => 'Inband Probe Failed',
        14 => 'Return Code Failed',
        15 => 'ARP Failed',
        16 => 'Standby',
        17 => 'Inactive',
        18 => 'Max Load',
    ];

    public function discoverLoadBalancers(): Collection
    {
        $realServerAddresses = [];
        $realServers = $this->discoverRealServers($realServerAddresses);

        return collect()
            ->concat($this->discoverVirtualServers())
            ->concat($this->discoverServerFarms())
            ->concat($this->discoverServerFarmMembers($realServerAddresses))
            ->concat($realServers)
            ->values();
    }

    public function pollLoadBalancers(Collection $loadbalancers, WriteInterface $datastore): void
    {
        $byType = $loadbalancers->groupBy(fn (Loadbalancer $lb): string => $lb->type->value);

        if ($byType->has(LoadBalancerType::VirtualServer->value)) {
            $this->pollVirtualServers($byType->get(LoadBalancerType::VirtualServer->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::Pool->value)) {
            $this->pollServerFarms($byType->get(LoadBalancerType::Pool->value), $datastore);
        }
        if ($byType->has(LoadBalancerType::PoolMember->value)) {
            $this->pollServerFarmMembers($byType->get(LoadBalancerType::PoolMember->value), $datastore);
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
            'CISCO-SLB-MIB::slbVServerClassMap',
            'CISCO-SLB-MIB::slbVServerPolicyMap',
            'CISCO-SLB-MIB::slbVServerState',
            'CISCO-SLB-MIB::slbVServerStateChangeDescr',
        ])->throwIfConnectionError()->valuesByIndex();

        if ($rows === []) {
            return [];
        }

        $ipRows = SnmpQuery::numericIndex()->walk([
            'CISCO-SLB-MIB::slbVServerIpAddress',
            'CISCO-SLB-MIB::slbVServerPortLow',
        ])->throwIfConnectionError()->valuesByIndex();

        $vipByVserver = [];
        foreach ($ipRows as $ipIndex => $ipRow) {
            $vsIndex = Str::beforeLast((string) $ipIndex, '.');
            if ($vsIndex !== '' && ! isset($vipByVserver[$vsIndex])) {
                $vipByVserver[$vsIndex] = $ipRow;
            }
        }

        $discovered = [];
        foreach ($rows as $index => $row) {
            $rawName = trim((string) ($row['CISCO-SLB-MIB::slbVServerClassMap'] ?? ''));
            if ($rawName === '') {
                continue;
            }

            $name = Str::chopStart($rawName, 'class-map-');
            if ($name === '') {
                $name = $rawName;
            }

            $vip = $vipByVserver[(string) $index] ?? [];
            $port = isset($vip['CISCO-SLB-MIB::slbVServerPortLow']) ? (int) $vip['CISCO-SLB-MIB::slbVServerPortLow'] : 0;
            $policyMap = trim((string) ($row['CISCO-SLB-MIB::slbVServerPolicyMap'] ?? ''));

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::VirtualServer,
                'lb_index' => (string) $index,
                'name' => $name,
                'address' => $this->parseIp($vip['CISCO-SLB-MIB::slbVServerIpAddress'] ?? null),
                'port' => $port > 0 ? $port : null,
                'extra' => $policyMap !== '' ? ['policy_map' => $policyMap] : null,
            ], $this->virtualServerStatus(
                $row['CISCO-SLB-MIB::slbVServerState'] ?? null,
                $row['CISCO-SLB-MIB::slbVServerStateChangeDescr'] ?? null,
            ));
        }

        return $discovered;
    }

    /**
     * @return list<Loadbalancer>
     */
    private function discoverServerFarms(): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-SLB-MIB::slbServerFarmPredictor',
            'CISCO-SLB-EXT-MIB::cslbxServerFarmState',
            'CISCO-SLB-EXT-MIB::cslbxServerFarmDescription',
        ])->throwIfConnectionError()->valuesByIndex();

        $discovered = [];
        foreach ($rows as $index => $row) {
            $name = Oid::stringFromOid((string) $index, 'ns');
            if ($name === '') {
                continue;
            }

            $predictor = isset($row['CISCO-SLB-MIB::slbServerFarmPredictor'])
                ? (self::PREDICTORS[(int) $row['CISCO-SLB-MIB::slbServerFarmPredictor']] ?? null)
                : null;
            $description = trim((string) ($row['CISCO-SLB-EXT-MIB::cslbxServerFarmDescription'] ?? ''));

            $extra = array_filter([
                'predictor' => $predictor,
                'description' => $description !== '' ? $description : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::Pool,
                'lb_index' => (string) $index,
                'name' => $name,
                'extra' => $extra !== [] ? $extra : null,
            ], $this->serverFarmStatus($row['CISCO-SLB-EXT-MIB::cslbxServerFarmState'] ?? null));
        }

        return $discovered;
    }

    /**
     * @param  array<string, string>  $addressesByKey
     * @return list<Loadbalancer>
     */
    private function discoverRealServers(array &$addressesByKey): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-ENHANCED-SLB-MIB::cesRserverIpAddress',
            'CISCO-ENHANCED-SLB-MIB::cesRserverDescription',
            'CISCO-ENHANCED-SLB-MIB::cesRserverAdminWeight',
            'CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus',
            'CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus',
            'CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr',
        ])->throwIfConnectionError()->valuesByIndex();

        $discovered = [];
        foreach ($rows as $index => $row) {
            $name = Oid::stringFromOid((string) $index, 'ns');
            if ($name === '') {
                continue;
            }

            $entity = Str::before((string) $index, '.');
            $address = $this->parseIp($row['CISCO-ENHANCED-SLB-MIB::cesRserverIpAddress'] ?? null);
            if ($address !== null) {
                $addressesByKey["$entity|$name"] = $address;
                $addressesByKey[$name] ??= $address;
            }

            $description = trim((string) ($row['CISCO-ENHANCED-SLB-MIB::cesRserverDescription'] ?? ''));
            $extra = array_filter([
                'weight' => isset($row['CISCO-ENHANCED-SLB-MIB::cesRserverAdminWeight'])
                    ? (int) $row['CISCO-ENHANCED-SLB-MIB::cesRserverAdminWeight']
                    : null,
                'description' => $description !== '' ? $description : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::RealServer,
                'lb_index' => (string) $index,
                'name' => $name,
                'address' => $address,
                'extra' => $extra !== [] ? $extra : null,
            ], $this->realServerStatus(
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr'] ?? null,
            ));
        }

        return $discovered;
    }

    /**
     * @param  array<string, string>  $realServerAddresses
     * @return list<Loadbalancer>
     */
    private function discoverServerFarmMembers(array $realServerAddresses): array
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverDescr',
        ])->throwIfConnectionError()->valuesByIndex();

        $discovered = [];
        foreach ($rows as $index => $row) {
            $parsed = $this->parseFarmRserverIndex((string) $index);
            if ($parsed === null) {
                continue;
            }

            $description = trim((string) ($row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverDescr'] ?? ''));
            $extra = array_filter([
                'weight' => isset($row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight'])
                    ? (int) $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperWeight']
                    : null,
                'description' => $description !== '' ? $description : null,
            ], fn (mixed $v): bool => $v !== null);

            $discovered[] = $this->makeLoadbalancer([
                'type' => LoadBalancerType::PoolMember,
                'lb_index' => (string) $index,
                'name' => $parsed['rserver'],
                'address' => $realServerAddresses["{$parsed['entity']}|{$parsed['rserver']}"] ?? $realServerAddresses[$parsed['rserver']] ?? null,
                'port' => $parsed['port'] > 0 ? $parsed['port'] : null,
                'pool' => $parsed['farm'],
                'extra' => $extra !== [] ? $extra : null,
            ], $this->realServerStatus(
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr'] ?? null,
            ));
        }

        return $discovered;
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollVirtualServers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-SLB-MIB::slbVServerState',
            'CISCO-SLB-MIB::slbVServerStateChangeDescr',
            'CISCO-SLB-MIB::slbVServerNumberOfConnections',
            'CISCO-SLB-MIB::slbVServerTotalConnections',
            'CISCO-SLB-MIB::slbVServerDroppedConnections',
            'CISCO-SLB-MIB::slbVServerClientPacketCounts',
            'CISCO-SLB-MIB::slbVServerPacketCounts',
            'CISCO-SLB-MIB::slbVServerClientByteCounts',
            'CISCO-SLB-MIB::slbVServerByteCounts',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('pktsout', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesout', 'COUNTER', 0)
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0)
            ->addDataset('dropped', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->virtualServerStatus(
                $row['CISCO-SLB-MIB::slbVServerState'] ?? null,
                $row['CISCO-SLB-MIB::slbVServerStateChangeDescr'] ?? null,
            ));

            $this->writeMetric($datastore, $item, $rrdDef, [
                'pktsin' => $row['CISCO-SLB-MIB::slbVServerClientPacketCounts'] ?? null,
                'pktsout' => $row['CISCO-SLB-MIB::slbVServerPacketCounts'] ?? null,
                'bytesin' => $row['CISCO-SLB-MIB::slbVServerClientByteCounts'] ?? null,
                'bytesout' => $row['CISCO-SLB-MIB::slbVServerByteCounts'] ?? null,
                'totconns' => $row['CISCO-SLB-MIB::slbVServerTotalConnections'] ?? null,
                'curconns' => $row['CISCO-SLB-MIB::slbVServerNumberOfConnections'] ?? null,
                'dropped' => $row['CISCO-SLB-MIB::slbVServerDroppedConnections'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollServerFarms(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-SLB-EXT-MIB::cslbxServerFarmState',
            'CISCO-SLB-EXT-MIB::cslbxServerFarmTotalConns',
            'CISCO-SLB-EXT-MIB::cslbxServerFarmCurrConns',
            'CISCO-SLB-EXT-MIB::cslbxServerFarmFailedConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0)
            ->addDataset('failed', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->serverFarmStatus(
                $row['CISCO-SLB-EXT-MIB::cslbxServerFarmState'] ?? null,
            ));

            $this->writeMetric($datastore, $item, $rrdDef, [
                'totconns' => $row['CISCO-SLB-EXT-MIB::cslbxServerFarmTotalConns'] ?? null,
                'curconns' => $row['CISCO-SLB-EXT-MIB::cslbxServerFarmCurrConns'] ?? null,
                'failed' => $row['CISCO-SLB-EXT-MIB::cslbxServerFarmFailedConns'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollServerFarmMembers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverTotalConns',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverCurrentConns',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverFailedConns',
            'CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverDroppedConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0)
            ->addDataset('failed', 'COUNTER', 0)
            ->addDataset('dropped', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->realServerStatus(
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverOperStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverAdminStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverStateDescr'] ?? null,
            ));

            $this->writeMetric($datastore, $item, $rrdDef, [
                'totconns' => $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverTotalConns'] ?? null,
                'curconns' => $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverCurrentConns'] ?? null,
                'failed' => $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverFailedConns'] ?? null,
                'dropped' => $row['CISCO-ENHANCED-SLB-MIB::cesServerFarmRserverDroppedConns'] ?? null,
            ]);
        }
    }

    /**
     * @param  Collection<int, Loadbalancer>  $items
     */
    private function pollRealServers(Collection $items, WriteInterface $datastore): void
    {
        $rows = SnmpQuery::numericIndex()->walk([
            'CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus',
            'CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus',
            'CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr',
            'CISCO-ENHANCED-SLB-MIB::cesRserverTotalConns',
            'CISCO-ENHANCED-SLB-MIB::cesRserverCurrConns',
            'CISCO-ENHANCED-SLB-MIB::cesRserverFailedConns',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0)
            ->addDataset('failed', 'COUNTER', 0);

        foreach ($items as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $this->applyStatus($item, $this->realServerStatus(
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverOperStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverAdminStatus'] ?? null,
                $row['CISCO-ENHANCED-SLB-MIB::cesRserverStatechangeDescr'] ?? null,
            ));

            $this->writeMetric($datastore, $item, $rrdDef, [
                'totconns' => $row['CISCO-ENHANCED-SLB-MIB::cesRserverTotalConns'] ?? null,
                'curconns' => $row['CISCO-ENHANCED-SLB-MIB::cesRserverCurrConns'] ?? null,
                'failed' => $row['CISCO-ENHANCED-SLB-MIB::cesRserverFailedConns'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, scalar|null>  $fields
     */
    private function writeMetric(
        WriteInterface $datastore,
        Loadbalancer $item,
        RrdDefinition $rrdDef,
        array $fields,
    ): void {
        $metric = $item->metricIdentity('loadbalancer');
        $datastore->write($metric->measurement, $fields, $metric->tags, [
            'metric' => $metric,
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
     * SlbVirtualServState: 1=outOfService, 2=inService, 3=standby, 4=inOperReal, 5=stbInOperReal, 6=testReal, 7=outOfMemory.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function virtualServerStatus(?string $state, ?string $descr): ?array
    {
        if ($state === null) {
            return null;
        }

        $code = (int) $state;
        if ($code === 2) {
            return [LoadBalancerStatus::Ok, null];
        }

        $cleanDescr = trim((string) $descr);
        $message = ($cleanDescr !== '' && strcasecmp($cleanDescr, 'OK') !== 0)
            ? $cleanDescr
            : (self::VSERVER_STATES[$code] ?? null);

        return match ($code) {
            1 => [LoadBalancerStatus::Disabled, $message],
            3, 6 => [LoadBalancerStatus::Warning, $message],
            4, 5, 7 => [LoadBalancerStatus::Error, $message],
            default => [LoadBalancerStatus::Unknown, $message],
        };
    }

    /**
     * cslbxServerFarmState: 1=active, 2=inactive.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function serverFarmStatus(?string $state): ?array
    {
        if ($state === null) {
            return null;
        }

        return match ((int) $state) {
            1 => [LoadBalancerStatus::Ok, null],
            2 => [LoadBalancerStatus::Error, 'Server Farm is Inactive'],
            default => [LoadBalancerStatus::Unknown, null],
        };
    }

    /**
     * SlbRealServerState + CiscoRserverAdminStatus (1=inService, 2=outOfService, 3=inServiceStandby).
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function realServerStatus(?string $operStatus, ?string $adminStatus, ?string $descr): ?array
    {
        if ($operStatus === null) {
            return null;
        }

        $code = (int) $operStatus;
        if ($code === 2) {
            return [LoadBalancerStatus::Ok, null];
        }

        $cleanDescr = trim((string) $descr);
        $message = ($cleanDescr !== '' && strcasecmp($cleanDescr, 'OK') !== 0)
            ? $cleanDescr
            : (self::RSERVER_STATES[$code] ?? null);

        if ($adminStatus !== null && (int) $adminStatus === 2) {
            return [LoadBalancerStatus::Disabled, $message];
        }

        return match ($code) {
            1, 17 => [LoadBalancerStatus::Disabled, $message],
            3, 9, 13, 14, 15 => [LoadBalancerStatus::Error, $message],
            4, 5, 6, 7, 8, 10, 11, 12, 16, 18 => [LoadBalancerStatus::Warning, $message],
            default => [LoadBalancerStatus::Unknown, $message],
        };
    }

    /**
     * Parse numeric index { slbEntity, slbServerFarmName, cesRserverName, cesServerFarmRserverPort }.
     *
     * @return array{entity: int, farm: string, rserver: string, port: int}|null
     */
    private function parseFarmRserverIndex(string $index): ?array
    {
        $parts = explode('.', $index);
        $count = count($parts);
        if ($count < 4) {
            return null;
        }

        $entity = (int) $parts[0];
        $farmLen = (int) $parts[1];
        $rserverLenOffset = 2 + $farmLen;
        if ($farmLen < 1 || $rserverLenOffset >= $count) {
            return null;
        }

        $rserverLen = (int) $parts[$rserverLenOffset];
        $portOffset = $rserverLenOffset + 1 + $rserverLen;
        if ($rserverLen < 1 || $portOffset !== $count - 1) {
            return null;
        }

        return [
            'entity' => $entity,
            'farm' => pack('C*', ...array_map(intval(...), array_slice($parts, 2, $farmLen))),
            'rserver' => pack('C*', ...array_map(intval(...), array_slice($parts, $rserverLenOffset + 1, $rserverLen))),
            'port' => (int) $parts[$portOffset],
        ];
    }

    private function parseIp(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return IP::fromHexString($raw, true)?->compressed();
    }
}
