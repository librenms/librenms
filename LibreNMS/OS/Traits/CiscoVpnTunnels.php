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
        $polled = collect($this->ipsecTunnelsByPeer());

        foreach ($polled->intersectByKeys($tunnels) as $peer => $rows) {
            $sum = fn (string $column, ?string $highCapacity = null): int => array_sum(array_map(fn (array $row): int => (int) ($row[$highCapacity ?? ''] ?? $row[$column] ?? 0), $rows));

            // existing rrd files have these counters in this order
            $metrics->record($tunnels[$peer], 'vpn_tunnel', [
                'TunInOctets' => $sum('cipSecTunInOctets', 'cipSecTunHcInOctets'),
                'TunInDecompOctets' => $sum('cipSecTunInDecompOctets', 'cipSecTunHcInDecompOctets'),
                'TunInPkts' => $sum('cipSecTunInPkts'),
                'TunInDropPkts' => $sum('cipSecTunInDropPkts'),
                'TunInReplayDropPkts' => $sum('cipSecTunInReplayDropPkts'),
                'TunInAuths' => $sum('cipSecTunInAuths'),
                'TunInAuthFails' => $sum('cipSecTunInAuthFails'),
                'TunInDecrypts' => $sum('cipSecTunInDecrypts'),
                'TunInDecryptFails' => $sum('cipSecTunInDecryptFails'),
                'TunOutOctets' => $sum('cipSecTunOutOctets', 'cipSecTunHcOutOctets'),
                'TunOutUncompOctets' => $sum('cipSecTunOutUncompOctets', 'cipSecTunHcOutUncompOctets'),
                'TunOutPkts' => $sum('cipSecTunOutPkts'),
                'TunOutDropPkts' => $sum('cipSecTunOutDropPkts'),
                'TunOutAuths' => $sum('cipSecTunOutAuths'),
                'TunOutAuthFails' => $sum('cipSecTunOutAuthFails'),
                'TunOutEncrypts' => $sum('cipSecTunOutEncrypts'),
                'TunOutEncryptFails' => $sum('cipSecTunOutEncryptFails'),
            ]);
        }

        return $polled->map($this->ipsecTunnelStatus(...));
    }

    /**
     * The device lists every phase 2 tunnel under an index that changes when it is negotiated again,
     * so the tunnels to one peer are reported together. Peers are known by their phase 1 identity, tunnels that
     * outlive their phase 1 tunnel are matched by address.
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

        $tunnels = collect($tunnels)
            ->map(fn (array $tunnel): array => $tunnel + ($ike[$tunnel['cipSecTunIkeTunnelIndex'] ?? ''] ?? []))
            ->sortBy(fn (array $tunnel): bool => empty($tunnel['cikeTunRemoteValue']));
        $known = $this->getDevice()->vpnTunnels()->whereNotNull('peer_addr')->pluck('tunnel_index', 'peer_addr')->all();

        $peers = [];
        foreach ($tunnels as $tunnel) {
            $address = (string) IP::fromHexString($tunnel['cipSecTunRemoteAddr'] ?? '', true);
            $peer = ($tunnel['cikeTunRemoteValue'] ?? '') ?: $known[$address] ?? $address;

            if ($peer !== '') {
                $known[$address] ??= $peer;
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
