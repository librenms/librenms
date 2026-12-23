<?php

/**
 * Firebrick.php
 *
 * Firebrick routers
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Data\TimeSeries\MetricCollector;
use App\Models\BgpPeer;
use App\Models\VpnTunnel;
use App\Models\Vrf;
use Illuminate\Support\Collection;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\OS;
use LibreNMS\Util\Bgp;
use SnmpQuery;

class Firebrick extends OS implements VpnTunnelDiscovery, VpnTunnelPolling
{
    /**
     * Sessions of every routing table are listed in the default context, with the table id as VRF
     *
     * @return Collection<int, BgpPeer>
     */
    public function discoverBgpPeers(): Collection
    {
        $peers = collect($this->walkBgpTable('', 'FIREBRICK-BGP-MIB', [
            'bgpPeerRemoteAs' => 'fbBgpPeerRemoteAS',
            'vrf' => 'fbBgpPeerTableId',
            'bgpPeerState' => 'fbBgpPeerState',
            'bgpLocalAddr' => 'fbBgpPeerLocalAddress',
            'bgpPeerDescr' => 'fbBgpPeerName',
        ]))->map(function (array $row, int|string $index): ?BgpPeer {
            $parts = explode('.', (string) $index);
            $address = Bgp::shiftInetAddress($parts);
            $vrfId = $this->bgpVrfId($row['vrf'] ?? null);
            if (($row['bgpPeerState'] ?? null) == 'openWait') {
                $row['bgpPeerState'] = 'active';
            }
            unset($row['vrf']);

            return $this->makeBgpPeer($address, null, '', $vrfId, $row + ['bgpPeerAdminStatus' => 'start']);
        })->filter()->values();

        return $peers->isNotEmpty() ? $peers : $this->discoverBgp4MibPeers('');
    }

    public function discoverBgpLocalAs(): ?int
    {
        return $this->bgpLocalAsFallback(parent::discoverBgpLocalAs(), 'FIREBRICK-BGP-MIB::fbBgpPeerLocalAS');
    }

    /**
     * Routing tables are only listed by the BGP sessions in them, table 0 is the default
     */
    public function discoverVrfs(): Collection
    {
        return collect(SnmpQuery::hideMib()->walk('FIREBRICK-BGP-MIB::fbBgpPeerTableId')->throwIfConnectionError()->values())
            ->unique()
            ->filter(fn ($tableId): bool => is_numeric($tableId) && $tableId > 0)
            ->map(fn ($tableId): Vrf => new Vrf(['vrf_oid' => (string) $tableId, 'vrf_name' => (string) $tableId, 'mplsVpnVrfDescription' => '']))
            ->values();
    }

    public function discoverVrfPorts(Collection $vrfs): Collection
    {
        return new Collection;
    }

    /**
     * @return Collection<int, VpnTunnel>
     */
    public function discoverVpnTunnels(): Collection
    {
        return $this->ipsecConnections()->map(fn (array $connection, string $name): VpnTunnel => new VpnTunnel([
            'tunnel_index' => $name,
            'tunnel_name' => $name,
            'tunnel_status' => $this->ipsecConnectionStatus($connection),
            'peer_addr' => $connection['fbIPsecConnectionPeerAddress'] ?? null,
        ]))->values();
    }

    /**
     * @param  Collection<string, VpnTunnel>  $tunnels
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection
    {
        return $this->ipsecConnections()->map($this->ipsecConnectionStatus(...));
    }

    /**
     * @return Collection<string, array<string, string>>
     */
    private function ipsecConnections(): Collection
    {
        return collect(SnmpQuery::hideMib()->walk([
            'FIREBRICK-IPSEC-MIB::fbIPsecConnectionName',
            'FIREBRICK-IPSEC-MIB::fbIPsecConnectionState',
            'FIREBRICK-IPSEC-MIB::fbIPsecConnectionPeerAddress',
        ])->throwIfConnectionError()->valuesByIndex())->keyBy('fbIPsecConnectionName')->forget('');
    }

    /**
     * @param  array<string, string>  $connection
     */
    private function ipsecConnectionStatus(array $connection): VpnTunnelStatus
    {
        return match ($connection['fbIPsecConnectionState'] ?? null) {
            '1' => VpnTunnelStatus::Disabled, // profileOff
            '2', '3' => VpnTunnelStatus::Idle, // awaitPeer, awaitDemand
            '0', '4', '5', '6', '10' => VpnTunnelStatus::Down, // badConfig, lingering, awaitRecon, down, closing
            '7', '8', '9', '11' => VpnTunnelStatus::Negotiating, // initEAP, initAuth, initNeg, childless
            '12' => VpnTunnelStatus::Active, // connected
            default => VpnTunnelStatus::Unknown,
        };
    }
}
