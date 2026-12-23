<?php

namespace App\Graphs\Vpntunnel;

use App\Data\Graphing\GraphPageContext;
use App\Data\TimeSeries\MetricIdentity;
use App\Graphs\AbstractSeriesGraph;
use App\Models\VpnTunnel;
use LibreNMS\Exceptions\NoGraphData;

/**
 * A graph of one VPN tunnel, viewable by users who can view the tunnel
 */
abstract class VpntunnelGraph extends AbstractSeriesGraph
{
    private ?VpnTunnel $tunnel = null;

    protected function isAuthorized(): bool
    {
        $tunnel = $this->findTunnel();

        return $tunnel instanceof VpnTunnel && $this->canView($tunnel);
    }

    protected function validation(): array
    {
        return ['id' => 'required|integer'];
    }

    public function getPageContext(): GraphPageContext
    {
        $tunnel = $this->findTunnel();

        return new GraphPageContext($tunnel?->device, subtitle: $tunnel instanceof VpnTunnel ? __('graph.vpntunnel.subtitle', ['name' => $tunnel->displayName()]) : null);
    }

    public function getTitle(): string
    {
        $tunnel = $this->tunnel();

        return $tunnel->device?->shortDisplayName() . '::' . $tunnel->displayName();
    }

    /**
     * @throws NoGraphData
     */
    protected function metric(): MetricIdentity
    {
        return $this->tunnel()->metricIdentity('vpn_tunnel');
    }

    /**
     * @throws NoGraphData
     */
    private function tunnel(): VpnTunnel
    {
        return $this->findTunnel() ?? throw new NoGraphData;
    }

    private function findTunnel(): ?VpnTunnel
    {
        return $this->params->id === null ? null : ($this->tunnel ??= VpnTunnel::with('device')->find($this->params->id));
    }
}
