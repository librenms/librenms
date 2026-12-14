<?php

/**
 * DiscoveryProtocols.php
 *
 * Discover links to neighbors via LLDP, CDP, and FDP and autodiscover new devices
 * found through discovery protocols and OSPF.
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

namespace LibreNMS\Modules;

use App\Actions\Device\AutoDiscoverDevice;
use App\Actions\Device\BuildDefaultPollingMethods;
use App\Actions\Device\ValidateDeviceAndCreate;
use App\Facades\LibrenmsConfig;
use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Ipv4Mac;
use App\Models\Link;
use App\Models\Port;
use App\Models\PortsFdb;
use App\Observers\ModuleModelObserver;
use Illuminate\Database\Eloquent\Builder; use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\NeighborFinder;
use LibreNMS\Discovery\Neighbors\NeighborParser;
use LibreNMS\Enum\LldpPortIdSubtype;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\HostExistsException;
use LibreNMS\Exceptions\HostUnreachableException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\IP;
use LibreNMS\Util\Mac;

class DiscoveryProtocols implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    private NeighborFinder $finder;
    /** @var array<string, Device|null> autodiscovery results by target, so each target is only tried once */
    private array $autodiscovered = [];

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return ['ports'];
    }

    /**
     * @return PollingMethodType[]
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    /**
     * @inheritDoc
     */
    public function shouldPoll(OS $os): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function discover(OS $os): void
    {
        $device = $os->getDevice();
        $this->finder = new NeighborFinder;
        $this->autodiscovered = [];

        $neighbors = $os->discoverNeighbors();
        foreach ($neighbors->countBy('protocol') as $protocol => $count) {
            Log::info(strtoupper($protocol) . ": $count neighbors");
        }

        $links = $neighbors
            ->map(fn (Neighbor $neighbor): ?Link => $this->makeLink($neighbor, $device))
            ->filter();

        if ($this->fdbNeighborsEnabled($device)) {
            $knownLinkDeviceTypes = Device::query()
                ->whereIn('device_id', $links->pluck('remote_device_id')->filter()->unique())
                ->pluck('type', 'device_id');

            foreach ($this->fdbLinks($device, $links) as $fdbLink) {
                if ($fdbLink->remote_port_id === null && $links->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $fdbLink->local_port_id)) {
                    continue;
                }

                $hasNonServerProtocolLink = $links->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $fdbLink->local_port_id
                    && $knownLinkDeviceTypes->get((int) $link->remote_device_id) !== 'server');
                if ($hasNonServerProtocolLink) {
                    continue;
                }

                $existingDirectLink = $links->first(fn (Link $link): bool => (int) $link->local_port_id === (int) $fdbLink->local_port_id
                    && (int) $link->remote_device_id === (int) $fdbLink->remote_device_id
                    && (int) $link->remote_port_id === (int) $fdbLink->remote_port_id);
                if ($existingDirectLink !== null) {
                    continue;
                }

                $links = $links->reject(fn (Link $link): bool => (int) $link->local_port_id === (int) $fdbLink->local_port_id)
                    ->push($fdbLink);
            }
        }

        ModuleModelObserver::observe(Link::class, 'Links');
        $this->syncModels($device, 'links', $links, $device->links()->get());
        ModuleModelObserver::done();

        Link::deleteOrphans();

        if (LibrenmsConfig::get('autodiscovery.ospf') === true) {
            $this->autoDiscoverIps($device, $device->ospfNbrs()->distinct()->pluck('ospfNbrIpAddr'), 'OSPF');
        }

        if (LibrenmsConfig::get('autodiscovery.ospfv3') === true) {
            $this->autoDiscoverIps($device, $device->ospfv3Nbrs()->distinct()->pluck('ospfv3NbrAddress'), 'OSPFv3');
        }
    }

    /**
     * @inheritDoc
     */
    public function poll(OS $os, DataStorageInterface $datastore): void
    {
        // no polling
    }

    /**
     * @inheritDoc
     */
    public function dataExists(Device $device): bool
    {
        return $device->links()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        return $device->links()->delete();
    }

    /**
     * @return array{links: Collection<int, Link>}|null
     */
    public function dump(Device $device, string $type): ?array
    {
        if ($type === 'poller') {
            return null;
        }

        return [
            'links' => $device->links()
                ->leftJoin('ports', 'links.local_port_id', 'ports.port_id')
                ->select(['links.*', 'ports.ifAlias', 'ports.ifDescr', 'ports.ifName'])
                ->orderBy('ports.ifAlias')->orderBy('ports.ifDescr')->orderBy('ports.ifName')
                ->orderBy('remote_hostname')->orderBy('remote_version')->orderBy('remote_port')
                ->get()->map->makeHidden(['id', 'local_device_id', 'local_port_id', 'remote_device_id', 'remote_port_id']),
        ];
    }

    private function makeLink(Neighbor $neighbor, Device $device): ?Link
    {
        // find or add the device even when the link can't be created
        $remoteDevice = $this->finder->findDevice($neighbor) ?? $this->autoDiscover($neighbor, $device);

        if ($neighbor->localPortId === null) {
            Log::debug("Skipping $neighbor->protocol neighbor $neighbor->sysName: local port not found");

            return null;
        }

        $remotePort = $remoteDevice instanceof Device ? $this->finder->findPort($neighbor, $remoteDevice) : null;
        $remoteHostname = $neighbor->sysName
            ?: ($remoteDevice instanceof Device ? ($remoteDevice->sysName ?: $remoteDevice->hostname) : '')
            ?: $neighbor->sysDescr;

        if ($remoteHostname === '') {
            Log::debug("Skipping $neighbor->protocol neighbor on port $neighbor->localPortId: no name");

            return null;
        }

        return new Link([
            'local_port_id' => $neighbor->localPortId,
            'local_device_id' => $device->device_id,
            'protocol' => mb_substr($neighbor->protocol, 0, 11),
            'remote_hostname' => mb_substr($remoteHostname, 0, 128),
            'remote_device_id' => $remoteDevice->device_id ?? 0,
            'remote_port_id' => $remotePort?->port_id,
            'remote_port' => mb_substr($this->remotePortLabel($neighbor), 0, 128),
            'remote_platform' => $neighbor->platform === null ? null : mb_substr($neighbor->platform, 0, 256),
            'remote_version' => mb_substr($neighbor->sysDescr, 0, 256),
        ]);
    }

    private function fdbNeighborsEnabled(Device $device): bool
    {
        $override = $device->getAttrib('override_fdb_neighbors');
        if ($override !== null) {
            return $override === 'true';
        }

        return (bool) LibrenmsConfig::get('discovery.fdb_neighbors', true);
    }

    /**
     * Infer direct managed-switch neighbors only when each side's FDB confirms
     * the other's interface MAC on exactly one port.
     *
     * @return Collection<int, Link>
     */
    private function fdbLinks(Device $device, Collection $knownLinks): Collection
    {
        $links = collect();
        $localPorts = $device->ports()->isNotDeleted()->get(['port_id', 'ifName', 'ifDescr', 'ifPhysAddress']);

        foreach ($localPorts as $localPort) {
            $localMac = NeighborParser::parseMac($localPort->ifPhysAddress);
            $learnedMacs = PortsFdb::query()
                ->where('device_id', $device->device_id)
                ->where('port_id', $localPort->port_id)
                ->where('updated_at', '>=', now()->subDay())
                ->pluck('mac_address')
                ->map(fn (string $mac): ?string => NeighborParser::parseMac($mac))
                ->filter()
                ->unique()
                ->values();
            if ($learnedMacs->isEmpty()) {
                continue;
            }

            if ($localMac === null) {
                $endpointLink = $learnedMacs->count() === 1
                    && ! $knownLinks->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $localPort->port_id)
                    ? $this->fdbEndpointLink($device, $localPort, $learnedMacs->first())
                    : null;
                if ($endpointLink instanceof Link) {
                    $links->push($endpointLink);
                }

                continue;
            }

            $candidatePorts = Port::query()
                ->where('device_id', '!=', $device->device_id)
                ->whereIn('ifPhysAddress', $learnedMacs)
                ->whereHas('device', fn (Builder $query): Builder => $query->where('type', 'network'))
                ->get(['port_id', 'device_id'])
                ->groupBy('device_id');
            if ($candidatePorts->count() !== 1) {
                if ($learnedMacs->count() === 1 && ! $knownLinks->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $localPort->port_id)) {
                    $links->push($this->fdbEndpointLink($device, $localPort, $learnedMacs->first()));
                }

                continue;
            }

            $remoteDeviceId = (int) $candidatePorts->keys()->first();
            $remotePortIds = PortsFdb::query()
                ->where('device_id', $remoteDeviceId)
                ->whereIn('mac_address', [$localMac, Mac::parse($localMac)->readable()])
                ->where('updated_at', '>=', now()->subDay())
                ->distinct()
                ->pluck('port_id');
            if ($remotePortIds->count() !== 1) {
                if ($learnedMacs->count() === 1 && ! $knownLinks->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $localPort->port_id)) {
                    $links->push($this->fdbEndpointLink($device, $localPort, $learnedMacs->first()));
                }

                continue;
            }

            $remotePort = Port::query()
                ->where('device_id', $remoteDeviceId)
                ->where('port_id', $remotePortIds->first())
                ->isNotDeleted()
                ->first(['port_id', 'device_id', 'ifName', 'ifDescr']);
            if ($remotePort === null) {
                if ($learnedMacs->count() === 1 && ! $knownLinks->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $localPort->port_id)) {
                    $links->push($this->fdbEndpointLink($device, $localPort, $learnedMacs->first()));
                }

                continue;
            }

            $remoteDevice = Device::query()->find($remoteDeviceId);
            if ($remoteDevice === null) {
                if ($learnedMacs->count() === 1 && ! $knownLinks->contains(fn (Link $link): bool => (int) $link->local_port_id === (int) $localPort->port_id)) {
                    $links->push($this->fdbEndpointLink($device, $localPort, $learnedMacs->first()));
                }

                continue;
            }

            $links->push(new Link([
                'local_port_id' => $localPort->port_id,
                'local_device_id' => $device->device_id,
                'protocol' => 'fdb',
                'remote_hostname' => mb_substr($remoteDevice->sysName ?: $remoteDevice->hostname, 0, 128),
                'remote_device_id' => $remoteDevice->device_id,
                'remote_port_id' => $remotePort->port_id,
                'remote_port' => mb_substr($remotePort->ifName ?: $remotePort->ifDescr ?: '', 0, 128),
                'remote_platform' => $remoteDevice->hardware === null ? null : mb_substr($remoteDevice->hardware, 0, 256),
                'remote_version' => mb_substr($remoteDevice->sysDescr ?? '', 0, 256),
            ]));
        }

        return $links;
    }

    private function fdbEndpointLink(Device $device, Port $localPort, string $mac): Link
    {
        $readableMac = Mac::parse($mac)->readable();
        $addresses = Ipv4Mac::query()
            ->where('mac_address', $mac)
            ->distinct()
            ->pluck('ipv4_address')
            ->filter(fn (mixed $address): bool => is_string($address) && IP::isValid($address))
            ->unique()
            ->values();
        $ip = $addresses->count() === 1 ? $addresses->first() : null;
        $managedIpDevice = $ip ? (Device::findByIp($ip) ?? Device::where('hostname', $ip)->first()) : null;
        $remoteDevice = $managedIpDevice?->device_id === $device->device_id ? null : $managedIpDevice;
        $parsedIp = $ip === null ? null : IP::parse($ip, true);
        $ipAllowedForAutodiscovery = $parsedIp !== null
            && $parsedIp->inNetworks(LibrenmsConfig::get('nets'))
            && ! $parsedIp->inNetworks(LibrenmsConfig::get('autodiscovery.nets-exclude'));

        if ($ip !== null && $managedIpDevice === null && $ipAllowedForAutodiscovery) {
            $candidate = new Device([
                'hostname' => $ip,
                'sysName' => $ip,
                'os' => 'ping',
                'poller_group' => $device->poller_group,
            ]);

            try {
                $pollingMethods = collect([
                    app(BuildDefaultPollingMethods::class)->buildMethod($candidate, PollingMethodType::Icmp),
                ]);

                if (app(ValidateDeviceAndCreate::class)->execute($candidate, $pollingMethods)) {
                    $remoteDevice = $candidate;
                    Log::info("Added ping-only device $ip from unique FDB MAC $readableMac on {$device->hostname} {$localPort->ifName}");
                } else {
                    Log::warning("LibreNMS did not add FDB-inferred endpoint $ip as a ping-only device");
                }
            } catch (HostExistsException) {
                $managedIpDevice = Device::findByIp($ip) ?? Device::where('hostname', $ip)->first();
                $remoteDevice = $managedIpDevice?->device_id === $device->device_id ? null : $managedIpDevice;
                if ($managedIpDevice === null) {
                    Log::warning("FDB-inferred endpoint $ip already exists but could not be resolved to a LibreNMS device");
                }
            } catch (HostUnreachableException $exception) {
                Log::warning("Could not add FDB-inferred endpoint $ip as ping-only device: {$exception->getMessage()}");
            }
        }

        return new Link([
            'local_port_id' => $localPort->port_id,
            'local_device_id' => $device->device_id,
            'protocol' => 'fdb',
            'remote_hostname' => mb_substr($remoteDevice?->sysName ?: $ip ?: "MAC $readableMac", 0, 128),
            'remote_device_id' => $remoteDevice->device_id ?? 0,
            'remote_port' => $readableMac,
            'remote_platform' => null,
            'remote_version' => 'FDB-inferred endpoint from the only MAC learned on this port; may be behind an unmanaged bridge.',
        ]);
    }

    /**
     * Human-readable name of the neighbor's port
     */
    private function remotePortLabel(Neighbor $neighbor): string
    {
        if ($neighbor->portIdSubtype === LldpPortIdSubtype::MacAddress && $neighbor->portMac !== null) {
            return Mac::parse($neighbor->portMac)->readable();
        }

        return $neighbor->portId !== '' ? $neighbor->portId : $neighbor->portDescr;
    }

    /**
     * Try to add the neighbor as a new device by name, then by ip
     */
    private function autoDiscover(Neighbor $neighbor, Device $device): ?Device
    {
        if (LibrenmsConfig::get('autodiscovery.xdp') !== true || $this->isExcludedFromAutodiscovery($neighbor)) {
            return null;
        }

        $ambiguousIp = $this->finder->hasAmbiguousIp($neighbor);
        $targets = [$neighbor->sysName];
        if ($ambiguousIp && IP::parse($neighbor->sysName, true)?->compressed() === IP::parse($neighbor->managementIp ?? '', true)?->compressed()) {
            $targets = [];
        }
        // Reprobing an address already shared by monitored devices cannot resolve
        // its identity. A new DNS name may still discover a legitimate neighbor.
        if (LibrenmsConfig::get('discovery_by_ip', false) && ! $ambiguousIp) {
            $targets[] = $neighbor->managementIp;
        }

        foreach (array_filter($targets) as $target) {
            // normalize so the same target written differently is only tried once
            $key = IP::parse($target, true)?->compressed() ?? strtolower(rtrim($target, '.'));

            if (! array_key_exists($key, $this->autodiscovered)) {
                $port = PortCache::get($neighbor->localPortId);
                $this->autodiscovered[$key] = app(AutoDiscoverDevice::class)->execute($target, $device, strtoupper($neighbor->protocol), $port);
            }

            if ($this->autodiscovered[$key]) {
                return $this->autodiscovered[$key];
            }
        }

        return null;
    }

    private function isExcludedFromAutodiscovery(Neighbor $neighbor): bool
    {
        $checks = [
            'autodiscovery.xdp_exclude.sysname_regexp' => $neighbor->sysName,
            'autodiscovery.xdp_exclude.sysdesc_regexp' => $neighbor->sysDescr,
            'autodiscovery.cdp_exclude.platform_regexp' => $neighbor->platform,
        ];

        foreach ($checks as $setting => $value) {
            if (! $value) {
                continue;
            }

            foreach ((array) LibrenmsConfig::get($setting) as $regex) {
                if (preg_match($regex . 'i', $value)) {
                    Log::debug("$neighbor->sysName - regexp '$regex' matches '$value' - skipping device discovery");

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, string>  $addresses
     */
    private function autoDiscoverIps(Device $device, Collection $addresses, string $method): void
    {
        Log::info("$method autodiscovery: " . $addresses->count() . ' neighbors');

        foreach ($addresses as $address) {
            $ip = IP::parse($address, true);

            // check networks here to avoid unnecessary reverse dns lookups
            if ($ip === null
                || $ip->inNetworks(LibrenmsConfig::get('autodiscovery.nets-exclude'))
                || ! $ip->inNetworks(LibrenmsConfig::get('nets'))
                || Device::findByIp((string) $ip) instanceof Device) {
                continue;
            }

            app(AutoDiscoverDevice::class)->execute(gethostbyaddr((string) $ip) ?: (string) $ip, $device, $method);
        }
    }
}
