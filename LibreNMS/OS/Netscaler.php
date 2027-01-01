<?php

/*
 * Netscaler.php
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Loadbalancer;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Util\IP;
use LibreNMS\Util\Oid;
use SnmpQuery;

class Netscaler extends \LibreNMS\OS implements LoadBalancerDiscovery, LoadBalancerPolling, OSPolling
{
    /** EntityProtocolType values (NS-ROOT-MIB) */
    private const array PROTOCOL_TYPES = [
        0 => 'http',
        1 => 'ftp',
        2 => 'tcp',
        3 => 'udp',
        4 => 'sslBridge',
        5 => 'monitor',
        6 => 'monitorUdp',
        7 => 'nntp',
        8 => 'httpserver',
        9 => 'httpclient',
        10 => 'rpcserver',
        11 => 'rpcclient',
        12 => 'nat',
        13 => 'any',
        14 => 'ssl',
        16 => 'dns',
        17 => 'adns',
        18 => 'snmp',
        19 => 'ha',
        20 => 'monitorPing',
        21 => 'sslOtherTcp',
        22 => 'aaa',
        23 => 'secureMonitor',
        24 => 'sslvpnUdp',
        25 => 'rip',
        26 => 'dnsClient',
        27 => 'rpcServer',
        28 => 'rpcClient',
        36 => 'dhcrpa',
        39 => 'sipudp',
        40 => 'siptcp',
        41 => 'siptls',
        48 => 'dnstcp',
        49 => 'adnstcp',
        50 => 'rtsp',
        52 => 'push',
        53 => 'sslPush',
        54 => 'dhcpClient',
        55 => 'radius',
        61 => 'rdp',
        62 => 'mysql',
        63 => 'mssql',
        73 => 'diameter',
        74 => 'sslDiameter',
        75 => 'tftp',
        90 => 'tftp',
        91 => 'pptp',
        92 => 'gre',
        95 => 'fix',
        96 => 'sslFix',
        104 => 'userTcp',
        105 => 'userSslTcp',
        113 => 'mongo',
        114 => 'mongoTls',
        116 => 'mqtt',
        117 => 'mqttTls',
        118 => 'quicBridge',
        123 => 'serviceUnknown',
    ];

    public function discoverLoadBalancers(): Collection
    {
        $names = SnmpQuery::numericIndex()
            ->walk('NS-ROOT-MIB::vsvrFullName')
            ->throwIfConnectionError()
            ->valuesByIndex();

        if ($names === []) {
            return new Collection;
        }

        $rows = SnmpQuery::numericIndex()->walk([
            'NS-ROOT-MIB::vsvrIpAddress',
            'NS-ROOT-MIB::vsvrIp6Address',
            'NS-ROOT-MIB::vsvrPort',
            'NS-ROOT-MIB::vsvrType',
            'NS-ROOT-MIB::vsvrState',
        ])->throwIfConnectionError()->valuesByIndex();

        $discovered = new Collection;
        foreach ($names as $index => $nameRow) {
            $name = trim((string) ($nameRow['NS-ROOT-MIB::vsvrFullName'] ?? ''));
            if ($name === '') {
                continue;
            }

            $row = $rows[$index] ?? [];
            $port = isset($row['NS-ROOT-MIB::vsvrPort']) ? (int) $row['NS-ROOT-MIB::vsvrPort'] : 0;
            $protocol = $this->parseProtocol($row['NS-ROOT-MIB::vsvrType'] ?? null);
            $attributes = [
                'type' => LoadBalancerType::VirtualServer,
                'lb_index' => (string) $index,
                'name' => $name,
                'address' => $this->parseVserverAddress(
                    $row['NS-ROOT-MIB::vsvrIpAddress'] ?? null,
                    $row['NS-ROOT-MIB::vsvrIp6Address'] ?? null,
                ),
                'port' => $port > 0 ? $port : null,
                'extra' => $protocol !== null ? ['protocol' => $protocol] : null,
            ];

            $status = $this->vserverStatus($row['NS-ROOT-MIB::vsvrState'] ?? null);
            if ($status !== null) {
                [$attributes['status'], $attributes['status_message']] = $status;
            }

            $discovered->push(new Loadbalancer($attributes));
        }

        return $discovered;
    }

    public function pollLoadBalancers(Collection $loadbalancers, WriteInterface $datastore): void
    {
        $vservers = $loadbalancers->filter(fn (Loadbalancer $lb): bool => $lb->type === LoadBalancerType::VirtualServer);
        if ($vservers->isEmpty()) {
            return;
        }

        $rows = SnmpQuery::numericIndex()->walk([
            'NS-ROOT-MIB::vsvrState',
            'NS-ROOT-MIB::vsvrCurClntConnections',
            'NS-ROOT-MIB::vsvrTotalClients',
            'NS-ROOT-MIB::vsvrTotalPktsRecvd',
            'NS-ROOT-MIB::vsvrTotalPktsSent',
            'NS-ROOT-MIB::vsvrTotalRequestBytes',
            'NS-ROOT-MIB::vsvrTotalResponseBytes',
        ])->throwIfConnectionError()->valuesByIndex();

        $rrdDef = RrdDefinition::make()
            ->addDataset('pktsin', 'COUNTER', 0)
            ->addDataset('pktsout', 'COUNTER', 0)
            ->addDataset('bytesin', 'COUNTER', 0)
            ->addDataset('bytesout', 'COUNTER', 0)
            ->addDataset('totconns', 'COUNTER', 0)
            ->addDataset('curconns', 'GAUGE', 0);

        foreach ($vservers as $item) {
            $row = $rows[$item->lb_index] ?? null;
            if ($row === null) {
                continue;
            }

            $status = $this->vserverStatus($row['NS-ROOT-MIB::vsvrState'] ?? null);
            if ($status !== null) {
                [$item->status, $item->status_message] = $status;
            }

            $metric = $item->metricIdentity('loadbalancer');
            $datastore->write($metric->measurement, [
                'pktsin' => $row['NS-ROOT-MIB::vsvrTotalPktsRecvd'] ?? null,
                'pktsout' => $row['NS-ROOT-MIB::vsvrTotalPktsSent'] ?? null,
                'bytesin' => $row['NS-ROOT-MIB::vsvrTotalRequestBytes'] ?? null,
                'bytesout' => $row['NS-ROOT-MIB::vsvrTotalResponseBytes'] ?? null,
                'totconns' => $row['NS-ROOT-MIB::vsvrTotalClients'] ?? null,
                'curconns' => $row['NS-ROOT-MIB::vsvrCurClntConnections'] ?? null,
            ], $metric->tags, [
                'metric' => $metric,
                'rrd_def' => $rrdDef,
            ]);
        }
    }

    private function parseProtocol(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        return is_numeric($type)
            ? (self::PROTOCOL_TYPES[(int) $type] ?? $type)
            : $type;
    }

    private function parseVserverAddress(?string $ipv4, ?string $ipv6): ?string
    {
        if ($ipv4 !== null && $ipv4 !== '') {
            $parsed = IP::fromHexString($ipv4, true)?->compressed();
            if ($parsed !== null && $parsed !== '0.0.0.0') {
                return $parsed;
            }
        }

        if ($ipv6 !== null && $ipv6 !== '') {
            $parsed = IP::fromHexString($ipv6, true)?->compressed();
            if ($parsed !== null && $parsed !== '::') {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * EntityState: 1=down, 2=unknown, 3=busy, 4=outOfService, 5=transitionToOutOfService, 7=up, 8=transitionToOutOfServiceDown.
     *
     * @return array{LoadBalancerStatus, string|null}|null
     */
    private function vserverStatus(?string $state): ?array
    {
        if ($state === null) {
            return null;
        }

        return match ((int) $state) {
            7 => [LoadBalancerStatus::Ok, null],
            1 => [LoadBalancerStatus::Error, 'Down'],
            4 => [LoadBalancerStatus::Disabled, 'Out of Service'],
            3 => [LoadBalancerStatus::Warning, 'Busy'],
            5 => [LoadBalancerStatus::Warning, 'Transitioning to Out of Service'],
            8 => [LoadBalancerStatus::Warning, 'Transitioning to Out of Service (Down)'],
            default => [LoadBalancerStatus::Unknown, null],
        };
    }

    public function pollOS(DataStorageInterface $datastore): void
    {
        Log::info('IP:');

        // These are at the start of large trees that we don't want to walk the entirety of, so we snmp_get_multi them
        $oids_gauge = [
            'tcpCurServerConn',
            'tcpCurClientConn',
            'tcpActiveServerConn',
            'tcpCurClientConnClosing',
            'tcpCurServerConnEstablished',
            'tcpCurClientConnOpening',
            'tcpCurClientConnEstablished',
            'tcpCurServerConnClosing',
            'tcpSpareConn',
            'tcpSurgeQueueLen',
            'tcpCurServerConnOpening',
            'tcpCurPhysicalServers',
            'tcpReuseHit',
        ];

        $oids_counter = [
            'tcpTotServerConnOpened',
            'tcpTotServerConnClosed',
            'tcpTotClientConnOpened',
            'tcpTotClientConnClosed',
            'tcpTotSyn',
            'tcpTotSynProbe',
            'tcpTotSvrFin',
            'tcpTotCltFin',
            'tcpTotRxPkts',
            'tcpTotRxBytes',
            'tcpTotTxPkts',
            'tcpTotTxBytes',
            'tcpWaitToSyn',
            'tcpTotZombieCltConnFlushed',
            'tcpTotZombieSvrConnFlushed',
            'tcpTotZombieHalfOpenCltConnFlushed',
            'tcpTotZombieHalfOpenSvrConnFlushed',
            'tcpTotZombieActiveHalfCloseCltConnFlushed',
            'tcpTotZombieActiveHalfCloseSvrConnFlushed',
            'tcpTotZombiePassiveHalfCloseCltConnFlushed',
            'tcpTotZombiePassiveHalfCloseSrvConnFlushed',
            'tcpErrBadCheckSum',
            'tcpErrSynInSynRcvd',
            'tcpErrSynInEst',
            'tcpErrSynGiveUp',
            'tcpErrSynSentBadAck',
            'tcpErrSynRetry',
            'tcpErrFinRetry',
            'tcpErrFinGiveUp',
            'tcpErrFinDup',
            'tcpErrRst',
            'tcpErrRstNonEst',
            'tcpErrRstOutOfWindow',
            'tcpErrRstInTimewait',
            'tcpErrSvrRetrasmit',
            'tcpErrCltRetrasmit',
            'tcpErrFullRetrasmit',
            'tcpErrPartialRetrasmit',
            'tcpErrSvrOutOfOrder',
            'tcpErrCltOutOfOrder',
            'tcpErrCltHole',
            'tcpErrSvrHole',
            'tcpErrCookiePktSeqReject',
            'tcpErrCookiePktSigReject',
            'tcpErrCookiePktSeqDrop',
            'tcpErrCookiePktMssReject',
            'tcpErrRetransmit',
            'tcpErrRetransmitGiveUp',
            'pcbTotZombieCall',
            'tcpTotSynHeld',
            'tcpTotSynFlush',
            'tcpTotFinWaitClosed',
            'tcpErrAnyPortFail',
            'tcpErrIpPortFail',
            'tcpErrSentRst',
            'tcpErrBadStateConn',
            'tcpErrFastRetransmissions',
            'tcpErrFirstRetransmissions',
            'tcpErrSecondRetransmissions',
            'tcpErrThirdRetransmissions',
            'tcpErrForthRetransmissions',
            'tcpErrFifthRetransmissions',
            'tcpErrSixthRetransmissions',
            'tcpErrSeventhRetransmissions',
            'tcpErrDataAfterFin',
            'tcpErrRstThreshold',
            'tcpErrOutOfWindowPkts',
            'tcpErrSynDroppedCongestion',
            'tcpWaitData',
            'tcpErrStrayPkt',
        ];

        $oids = array_merge($oids_gauge, $oids_counter);

        $data = snmpwalk_cache_oid($this->getDeviceArray(), 'nsTcpStatsGroup', [], 'NS-ROOT-MIB');

        $shorten = [
            'tcp',
            'Active',
            'Passive',
            'Zombie',
        ];
        $short_replacement = [
            '',
            'Ac',
            'Ps',
            'Zom',
        ];

        $rrd_def = new RrdDefinition();
        foreach ($oids_gauge as $oid) {
            $oid_ds = str_replace($shorten, $short_replacement, $oid);
            $rrd_def->addDataset($oid_ds, 'GAUGE', null, 100000000000);
        }
        foreach ($oids_counter as $oid) {
            $oid_ds = str_replace($shorten, $short_replacement, $oid);
            $rrd_def->addDataset($oid_ds, 'COUNTER', null, 100000000000);
        }

        $fields = [];
        foreach ($oids as $oid) {
            $fields[$oid] = $data[0][$oid] ?? null;
        }

        $tags = ['rrd_def' => $rrd_def];
        $datastore->put($this->getDeviceArray(), 'netscaler-stats-tcp', $tags, $fields);

        $this->enableGraph('netscaler_tcp_conn');
        $this->enableGraph('netscaler_tcp_bits');
        $this->enableGraph('netscaler_tcp_pkts');
    }

    /**
     * Health counters are named by their index, the name tells the type
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('netscaler-health', SensorType::Fanspeed, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverHealthCounterSensors(): Collection
    {
        $sensors = new Collection;

        foreach (SnmpQuery::walk('NS-ROOT-MIB::sysHealthCounterValue')->throwIfConnectionError()->table(1) as $name => $data) {
            $name = trim((string) $name, '"');
            $value = $data['NS-ROOT-MIB::sysHealthCounterValue'] ?? null;
            $divisor = 1;
            if (str_contains($name, 'Temp')) {
                $type = SensorType::Temperature;
            } elseif (str_contains($name, 'Fan')) {
                $type = SensorType::Fanspeed;
            } elseif (str_contains($name, 'Volt') || str_contains($name, 'Vtt')) {
                $type = SensorType::Voltage;
                $divisor = 1000;
            } else {
                continue;
            }

            if (is_numeric($value)) {
                $sensors->push(new Sensor([
                    'poller_type' => 'snmp',
                    'sensor_class' => $type->value,
                    'sensor_oid' => '.1.3.6.1.4.1.5951.4.1.1.41.7.1.2.' . Oid::encodeString($name),
                    'sensor_index' => $name,
                    'sensor_type' => 'netscaler-health',
                    'sensor_descr' => $name,
                    'sensor_divisor' => $divisor,
                    'sensor_multiplier' => 1,
                    'sensor_current' => $value / $divisor,
                    'rrd_type' => 'GAUGE',
                ]));
            }
        }

        return $sensors;
    }
}
