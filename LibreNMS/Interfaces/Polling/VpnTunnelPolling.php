<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling;

use App\Data\TimeSeries\MetricCollector;
use App\Models\VpnTunnel;
use Illuminate\Support\Collection;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Exceptions\SnmpConnectionException;

interface VpnTunnelPolling
{
    /**
     * Poll the status of the discovered tunnels, keyed by tunnel_index. Tunnels left out are down.
     * Record the traffic counters of a tunnel as vpn_tunnel with TunInOctets, TunOutOctets, TunInPkts and TunOutPkts,
     * followed by any other counters the device has.
     *
     * @param  Collection<string, VpnTunnel>  $tunnels  the discovered tunnels by tunnel_index
     * @param  MetricCollector<VpnTunnel>  $metrics
     * @return Collection<string, VpnTunnelStatus>
     *
     * @throws SnmpConnectionException when the device did not answer, the last status is kept
     */
    public function pollVpnTunnels(Collection $tunnels, MetricCollector $metrics): Collection;
}
