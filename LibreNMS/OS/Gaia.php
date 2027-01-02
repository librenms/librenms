<?php

namespace LibreNMS\OS;

use App\Data\TimeSeries\MetricCollector;
use App\Facades\PortCache;
use App\Models\Ipv4Address;
use App\Models\VpnTunnel;
use Illuminate\Support\Collection;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\RRD\RrdDefinition;
use SnmpQuery;

class Gaia extends \LibreNMS\OS implements OSPolling, VpnTunnelDiscovery, VpnTunnelPolling
{
    public function pollOS(DataStorageInterface $datastore): void
    {
        $oids = ['fwLoggingHandlingRate.0', 'mgLSLogReceiveRate.0', 'fwNumConn.0', 'fwAccepted.0', 'fwRejected.0', 'fwDropped.0', 'fwLogged.0'];

        $data = snmp_get_multi($this->getDeviceArray(), $oids, '-OQUs', 'CHECKPOINT-MIB');

        //#############
        // Create firewall lograte/handlingrate rrd
        //#############
        if (is_numeric($data[0]['fwLoggingHandlingRate'] ?? null)) {
            $rrd_def = RrdDefinition::make()->addDataset('fwlograte', 'GAUGE', 0);

            $fields = [
                'fwlograte' => $data[0]['fwLoggingHandlingRate'],
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'gaia_firewall_lograte', $tags, $fields);
            $this->enableGraph('gaia_firewall_lograte');
        }

        //#############
        // Create MGMT logserver lograte rrd
        //#############
        if (is_numeric($data[0]['mgLSLogReceiveRate'] ?? null)) {
            $rrd_def = RrdDefinition::make()->addDataset('LogReceiveRate', 'GAUGE', 0);

            $fields = [
                'LogReceiveRate' => $data[0]['mgLSLogReceiveRate'],
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'gaia_logserver_lograte', $tags, $fields);
            $this->enableGraph('gaia_logserver_lograte');
        }

        //#############
        // Create firewall active connections rrd
        //#############
        if (is_numeric($data[0]['fwNumConn'] ?? null)) {
            $rrd_def = RrdDefinition::make()->addDataset('NumConn', 'GAUGE', 0);

            $fields = [
                'NumConn' => $data[0]['fwNumConn'],
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'gaia_connections', $tags, $fields);
            $this->enableGraph('gaia_connections');
        }

        //#############
        // Create firewall packets rrd
        //#############
        if (is_numeric($data[0]['fwAccepted'] ?? null) && is_numeric($data[0]['fwRejected'] ?? null) && is_numeric($data[0]['fwDropped'] ?? null) && is_numeric($data[0]['fwLogged'] ?? null)) {
            $rrd_def = RrdDefinition::make()
                ->addDataset('accepted', 'DERIVE', 0)
                ->addDataset('rejected', 'DERIVE', 0)
                ->addDataset('dropped', 'DERIVE', 0)
                ->addDataset('logged', 'DERIVE', 0);

            $fields = [
                'accepted' => $data[0]['fwAccepted'],
                'rejected' => $data[0]['fwRejected'],
                'dropped' => $data[0]['fwDropped'],
                'logged' => $data[0]['fwLogged'],
            ];

            $tags = ['rrd_def' => $rrd_def];
            $datastore->put($this->getDeviceArray(), 'gaia_firewall_packets', $tags, $fields);
            $this->enableGraph('gaia_firewall_packets');
        }
    }

    public function discoverIpv4Addresses(): Collection
    {
        $ips = parent::discoverIpv4Addresses();

        // on VSID 0 the cluster IPs are shared VIPs, keep the own addresses of the member
        if (collect(SnmpQuery::walk('CHECKPOINT-MIB::svnNetIfVsid')->throwIfConnectionError()->values())->min() < 1) {
            return $ips;
        }

        $clusterIps = SnmpQuery::walk('CHECKPOINT-MIB::haClusterIpTable')->throwIfConnectionError()
            ->mapTable(fn (array $data): Ipv4Address => new Ipv4Address([
                'port_id' => PortCache::getIdFromIfName($data['CHECKPOINT-MIB::haClusterIpIfName'] ?? '', $this->getDevice()),
                'ipv4_address' => $data['CHECKPOINT-MIB::haClusterIpAddr'] ?? '0.0.0.0',
                'ipv4_prefixlen' => $data['CHECKPOINT-MIB::haClusterIpNetMask'] ?? '',
                'context_name' => '',
            ]))
            ->filter(fn (Ipv4Address $ip): bool => $ip->port_id && $ip->ipv4_address !== '0.0.0.0');

        return $ips->reject(fn (Ipv4Address $ip): bool => $ip->context_name === '' && $clusterIps->contains('port_id', $ip->port_id))
            ->merge($clusterIps);
    }

    /**
     * @return Collection<int, VpnTunnel>
     */
    public function discoverVpnTunnels(): Collection
    {
        $tunnels = SnmpQuery::hideMib()->numericIndex()->walk([
            'CHECKPOINT-MIB::tunnelPeerIpAddr',
            'CHECKPOINT-MIB::tunnelPeerObjName',
            'CHECKPOINT-MIB::tunnelState',
            'CHECKPOINT-MIB::tunnelSourceIpAddr',
        ])->throwIfConnectionError()->valuesByIndex();

        return collect($tunnels)->map(fn (array $tunnel, string $index): VpnTunnel => new VpnTunnel([
            'tunnel_index' => $index,
            'tunnel_name' => $tunnel['tunnelPeerObjName'] ?? null,
            'tunnel_status' => $this->vpnTunnelStatus($tunnel['tunnelState'] ?? null),
            'local_addr' => $tunnel['tunnelSourceIpAddr'] ?? null,
            'peer_addr' => $tunnel['tunnelPeerIpAddr'] ?? null,
        ]))->values();
    }

    /**
     * @param  Collection<string, VpnTunnel>  $tunnels
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
    {
        return collect(SnmpQuery::hideMib()->numericIndex()->walk('CHECKPOINT-MIB::tunnelState')->throwIfConnectionError()->pluck('tunnelState'))
            ->map($this->vpnTunnelStatus(...));
    }

    private function vpnTunnelStatus(?string $state): VpnTunnelStatus
    {
        return match ($state) {
            '3' => VpnTunnelStatus::Active,
            '4', '131' => VpnTunnelStatus::Down, // destroy, down
            '129' => VpnTunnelStatus::Idle,
            '130', '132' => VpnTunnelStatus::Negotiating, // phase1, init
            default => VpnTunnelStatus::Unknown,
        };
    }
}
