<?php

namespace LibreNMS\OS\Traits;

use App\Data\TimeSeries\MetricCollector;
use App\Models\VpnTunnel;
use Illuminate\Support\Collection;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Util\IP;
use SnmpQuery;

trait CiscoVpnTunnels
{
    /**
     * @return Collection<int, VpnTunnel>
     */
    public function discoverVpnTunnels(): Collection
    {
        return collect($this->ipsecTunnelsByPeer())->map(fn (array $tunnels, string $peer): VpnTunnel => new VpnTunnel([
            'tunnel_index' => $peer,
            'tunnel_name' => array_first(array_filter(array_column($tunnels, 'cikeTunRemoteName'))),
            'tunnel_status' => $this->ipsecTunnelStatus($tunnels),
            'local_addr' => IP::fromHexString($tunnels[0]['cipSecTunLocalAddr'] ?? '', true)?->compressed(),
            'peer_addr' => IP::fromHexString($tunnels[0]['cipSecTunRemoteAddr'] ?? '', true)?->compressed(),
        ]))->values();
    }

    /**
     * @param  Collection<string, VpnTunnel>  $tunnels
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
    {
        // existing rrd files have these counters in this order
        $counters = [
            'InOctets', 'InDecompOctets', 'InPkts', 'InDropPkts', 'InReplayDropPkts',
            'InAuths', 'InAuthFails', 'InDecrypts', 'InDecryptFails',
            'OutOctets', 'OutUncompOctets', 'OutPkts', 'OutDropPkts',
            'OutAuths', 'OutAuthFails', 'OutEncrypts', 'OutEncryptFails',
        ];
        $polled = collect($this->ipsecTunnelsByPeer());

        foreach ($polled->intersectByKeys($tunnels) as $peer => $rows) {
            $fields = [];
            foreach ($counters as $counter) {
                $fields["Tun$counter"] = collect($rows)->sum(fn (array $row): int => (int) ($row["cipSecTunHc$counter"] ?? $row["cipSecTun$counter"] ?? 0));
            }
            $metrics->record($tunnels[$peer], 'vpn_tunnel', $fields);
        }

        return $polled->map($this->ipsecTunnelStatus(...));
    }

    /**
     * The device lists every phase 2 tunnel under an index that changes when it is negotiated again,
     * so the tunnels to one peer are reported together, by the identity of the peer in phase 1.
     *
     * @return array<string, list<array<string, string>>>
     */
    private function ipsecTunnelsByPeer(): array
    {
        $tunnels = SnmpQuery::hideMib()->walk('CISCO-IPSEC-FLOW-MONITOR-MIB::cipSecTunnelTable')->throwIfConnectionError()->valuesByIndex();
        if (empty($tunnels)) {
            return [];
        }

        $ike = SnmpQuery::hideMib()->walk([
            'CISCO-IPSEC-FLOW-MONITOR-MIB::cikeTunRemoteValue',
            'CISCO-IPSEC-FLOW-MONITOR-MIB::cikeTunRemoteName',
        ])->throwIfConnectionError()->valuesByIndex();

        // tunnels with an identity first, the others are matched to them by address
        $tunnels = collect($tunnels)
            ->map(fn (array $tunnel): array => $tunnel + ($ike[$tunnel['cipSecTunIkeTunnelIndex'] ?? ''] ?? []))
            ->sortBy(fn (array $tunnel): bool => empty($tunnel['cikeTunRemoteValue']));

        // current tunnels last, so they are used over removed ones with the same address
        $stored = $this->getDevice()->vpnTunnels()->withTrashed()->orderByDesc('deleted_at')->get(['tunnel_index', 'peer_addr']);
        $storedPeers = $stored->pluck('tunnel_index')->all();
        $storedPeerByAddress = $stored->whereNotNull('peer_addr')->pluck('tunnel_index', 'peer_addr');

        $peers = [];
        $peerByAddress = [];
        foreach ($tunnels as $tunnel) {
            $address = (string) IP::fromHexString($tunnel['cipSecTunRemoteAddr'] ?? '', true);
            $peer = $tunnel['cikeTunRemoteValue'] ?? '';

            if ($peer === '') {
                $peer = $storedPeerByAddress[$address] ?? $peerByAddress[$address] ?? $address;
            } elseif ($storedPeerByAddress->get($address) === $address && ! in_array($peer, $storedPeers, true)) {
                $peer = $address; // first found without an identity, keep its graph
            }

            if ($peer !== '') {
                $peerByAddress[$address] ??= $peer;
                $peers[$peer][] = $tunnel;
            }
        }

        return $peers;
    }

    /**
     * @param  list<array<string, string>>  $tunnels
     */
    private function ipsecTunnelStatus(array $tunnels): VpnTunnelStatus
    {
        return in_array('1', array_column($tunnels, 'cipSecTunStatus'), true) ? VpnTunnelStatus::Active : VpnTunnelStatus::Down;
    }
}
