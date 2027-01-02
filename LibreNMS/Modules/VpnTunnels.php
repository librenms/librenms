<?php

namespace LibreNMS\Modules;

use App\Data\TimeSeries\MetricCollector;
use App\Models\Device;
use App\Models\VpnTunnel;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\VpnTunnelDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\VpnTunnelPolling;
use LibreNMS\OS;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Traits\RequiresPollingMethod;

class VpnTunnels implements Module
{
    use RequiresPollingMethod;
    use SyncsModels;

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $os instanceof VpnTunnelDiscovery && $this->hasAvailableMethod($os);
    }

    public function discover(OS $os): void
    {
        if (! $os instanceof VpnTunnelDiscovery) {
            return;
        }

        try {
            $tunnels = $os->discoverVpnTunnels();
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, keeping the discovered VPN tunnels: ' . $snmpConnectionException->getMessage());

            return;
        }

        $device = $os->getDevice();
        ModuleModelObserver::observe(VpnTunnel::class);
        $device->vpnTunnels()->onlyTrashed()->get()
            ->whereInStrict('tunnel_index', $tunnels->pluck('tunnel_index'))
            ->each->restore();
        $this->syncModels($device, 'vpnTunnels', $tunnels, $device->vpnTunnels()->get());
        // without a status, removed tunnels do not match alert rules
        $device->vpnTunnels()->onlyTrashed()->update(['tunnel_status' => null]);
        ModuleModelObserver::done();
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof VpnTunnelPolling
            && $this->hasAvailableMethod($os)
            && $os->getDevice()->vpnTunnels()->exists();
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof VpnTunnelPolling) {
            return;
        }

        $tunnels = $os->getDevice()->vpnTunnels()->get()->keyBy('tunnel_index');
        /** @var MetricCollector<VpnTunnel> $metrics */
        $metrics = new MetricCollector(['vpn_tunnel']);

        try {
            $statuses = $os->pollVpnTunnels($tunnels, $metrics);
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, VPN tunnels were not updated: ' . $snmpConnectionException->getMessage());

            return;
        }

        ModuleModelObserver::observe(VpnTunnel::class);
        foreach ($tunnels as $index => $tunnel) {
            $tunnel->update(['tunnel_status' => $statuses->get($index, VpnTunnelStatus::Down)]);
        }
        ModuleModelObserver::done();

        foreach ($metrics->entries() as $entry) {
            // every file has the traffic counters, so any tunnel can be graphed
            $fields = $entry->fields + ['TunInOctets' => null, 'TunOutOctets' => null, 'TunInPkts' => null, 'TunOutPkts' => null];
            $rrdDefinition = RrdDefinition::make()->disableNameChecking(); // fields may be renamed for other datastores
            foreach (array_keys($fields) as $name) {
                $rrdDefinition->addDataset($name, 'DERIVE', 0);
            }

            $datastore->write($entry->identity->measurement, $fields, $entry->identity->tags, [
                'metric' => $entry->identity,
                'rrd_def' => $rrdDefinition,
            ]);
        }
    }

    public function dataExists(Device $device): bool
    {
        return $device->vpnTunnels()->exists();
    }

    public function cleanup(Device $device): int
    {
        return $device->vpnTunnels()->forceDelete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dump(Device $device, string $type): ?array
    {
        return [
            'vpn_tunnels' => $device->vpnTunnels()->orderBy('tunnel_index')
                ->get()->makeHidden(['tunnel_id', 'device_id']),
        ];
    }
}
