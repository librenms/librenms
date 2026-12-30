<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Discovery;

use App\Models\VpnTunnel;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\SnmpConnectionException;

interface VpnTunnelDiscovery
{
    /**
     * Discover the VPN tunnels of the device with their current status.
     * Set tunnel_index to something that does not change when the tunnel is negotiated again, tunnels and their
     * graphs are kept by it.
     *
     * @return Collection<int, VpnTunnel>
     *
     * @throws SnmpConnectionException when the device did not answer, the discovered tunnels are kept
     */
    public function discoverVpnTunnels(): Collection;
}
