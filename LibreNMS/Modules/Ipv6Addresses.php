<?php

namespace LibreNMS\Modules;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Ipv6Address;
use App\Models\Ipv6Network;
use App\Observers\ModuleModelObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use LibreNMS\Util\IPv6;
use SnmpQuery;

class Ipv6Addresses implements Module
{
    use SyncsModels;
    use RequiresPollingMethod;

    /**
     * @inheritDoc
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
        $ips = new Collection;
        if ($os instanceof Ipv6AddressDiscovery) {
            $ips = $os->discoverIpv6Addresses();
        }
        if ($ips->isEmpty()) {
            $ips = $this->discoverIpMib($os->getDevice());
        }
        if ($ips->isEmpty()) {
            $ips = $this->discoverIpv6Mib($os->getDevice());
        }

        // reject localhost and populate ipv6 networks
        $ips = $ips->reject(function (Ipv6Address $ip): bool {
            if (! $ip->port_id) {
                Log::debug("Skipping $ip->ipv6_compressed due to no matching port");

                return true;
            }

            return $ip->ipv6_compressed === '::1';
        })->each(function (Ipv6Address $ip): void {
            $ipv6 = IPv6::parse($ip->ipv6_address);

            // do not set a network for link-local addresses as they exist on all interfaces
            if ($ipv6->isLinkLocal()) {
                $ip->ipv6_network_id = 0;

                return;
            }

            // if the os did not set a network id and the ip has a valid prefixlen (no host addresses)
            if ($ip->ipv6_network_id === null && $ip->ipv6_prefixlen > 0 && $ip->ipv6_prefixlen < 128) {
                $network = Ipv6Network::firstOrCreate([
                    'ipv6_network' => $ipv6->getNetwork($ip->ipv6_prefixlen),
                    'context_name' => $ip->context_name,
                ]);

                $ip->ipv6_network_id = $network->ipv6_network_id;
            }
        });

        ModuleModelObserver::observe(Ipv6Address::class);
        $this->syncVrfContextModels($os->getDevice(), 'ipv6', $ips);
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
        return $device->ipv6()->exists();
    }

    /**
     * @inheritDoc
     */
    public function cleanup(Device $device): int
    {
        return $device->ipv6()->delete();
    }

    /**
     * @inheritDoc
     */
    public function dump(Device $device, string $type): ?array
    {
        if ($type === 'polling') {
            return null;
        }

        return [
            'ipv6_addresses' => $device->ipv6()
                ->leftJoin('ipv6_networks', 'ipv6_addresses.ipv6_network_id', 'ipv6_networks.ipv6_network_id')
                ->select(['ipv6_addresses.*', 'ipv6_network', 'ifIndex']) // already joined with ports
                ->orderBy('ipv6_address')->orderBy('ipv6_prefixlen')->orderBy('ifIndex')->orderBy('ipv6_addresses.context_name')
                ->get()->map->makeHidden(['ipv6_address_id', 'ipv6_network_id', 'port_id', 'laravel_through_key']),
        ];
    }

    private function discoverIpMib(Device $device): Collection
    {
        $ips = new Collection;
        foreach ($device->getVrfContexts() as $context_name) {
            $prefixOrigins = null; // only walked if a row needs it
            $ips = $ips->merge(SnmpQuery::context($context_name)
                ->enumStrings()
                ->walk([
                    'IP-MIB::ipAddressTable',
                ])->mapTable(function ($data, $ipAddressAddrType, $ipAddressAddr = '') use ($context_name, $device, &$prefixOrigins): ?Ipv6Address {
                    if (! in_array($ipAddressAddrType, ['ipv6', 'ipv6z'])) {
                        return null;
                    }

                    try {
                        Log::debug("Attempting to parse $ipAddressAddr");
                        $ifIndex = $data['IP-MIB::ipAddressIfIndex'] ?? 0;
                        $ip = $this->parseIp($ipAddressAddr);

                        return new Ipv6Address([
                            'port_id' => PortCache::getIdFromIfIndex($ifIndex, $device),
                            'ipv6_address' => $ip->uncompressed(),
                            'ipv6_compressed' => $ip->compressed(),
                            'ipv6_prefixlen' => $this->parsePrefixLen($data, $ipAddressAddrType, $ip, $context_name, $prefixOrigins),
                            'ipv6_origin' => $data['IP-MIB::ipAddressOrigin'] ?? 'unknown',
                            'context_name' => $context_name,
                        ]);
                    } catch (InvalidIpException $invalidIpException) {
                        Log::error('Failed to parse IP: ' . $invalidIpException->getMessage());

                        return null;
                    }
                }));
        }

        return $ips->filter();
    }

    /**
     * Discover addresses from the legacy IPv6-MIB.
     *
     * Some agents add a length subidentifier to the fixed-length IPv6 address index.
     * Some FS switches return an ASCII IPv6 address with its CIDR prefix.
     */
    public function discoverIpv6Mib(Device $device): Collection
    {
        $ips = new Collection;
        foreach ($device->getVrfContexts() as $context_name) {
            $ips = $ips->merge(SnmpQuery::numericIndex()->walk([
                'IPV6-MIB::ipv6AddrPfxLength',
                'IPV6-MIB::ipv6AddrType',
            ])->mapTable(function (array $data, string $ipv6IfIndex = '0', string ...$ipv6AddrIndex) use ($context_name, $device): ?Ipv6Address {
                try {
                    if (count($ipv6AddrIndex) === 17 && $ipv6AddrIndex[0] === '16') {
                        array_shift($ipv6AddrIndex);
                    }

                    if (count($ipv6AddrIndex) < 16 || ! array_all($ipv6AddrIndex, fn (string $octet): bool => ctype_digit($octet) && (int) $octet <= 255)) {
                        throw new InvalidIpException('Invalid IPv6-MIB address index: ' . implode('.', $ipv6AddrIndex));
                    }

                    if (count($ipv6AddrIndex) === 16) {
                        $ip = IPv6::fromSnmpString(implode('.', $ipv6AddrIndex));
                    } else {
                        $textAddress = implode('', array_map(fn (string $octet): string => chr((int) $octet), $ipv6AddrIndex));
                        if (! preg_match('/\A[0-9a-fA-F:.]+\/[0-9]{1,3}\z/', $textAddress)) {
                            throw new InvalidIpException('Invalid IPv6-MIB address index: ' . implode('.', $ipv6AddrIndex));
                        }

                        $ip = new IPv6($textAddress);
                        if ((string) $ip->cidr !== (string) ($data['IPV6-MIB::ipv6AddrPfxLength'] ?? '')) {
                            throw new InvalidIpException('IPv6-MIB address index prefix does not match ipv6AddrPfxLength: ' . $textAddress);
                        }
                    }

                    $origin = match ($data['IP-MIB::ipv6AddrType'] ?? null) {
                        'stateless' => 'linklayer',
                        'stateful' => 'manual',
                        'unknown' => 'unknown',
                        default => 'other',
                    };

                    return new Ipv6Address([
                        'port_id' => PortCache::getIdFromIfIndex($ipv6IfIndex, $device),
                        'ipv6_address' => $ip->uncompressed(),
                        'ipv6_compressed' => $ip->compressed(),
                        'ipv6_prefixlen' => $data['IPV6-MIB::ipv6AddrPfxLength'] ?? '',
                        'ipv6_origin' => $origin,
                        'context_name' => $context_name,
                    ]);
                } catch (InvalidIpException $invalidIpException) {
                    Log::error('Failed to parse IP: ' . $invalidIpException->getMessage());

                    return null;
                }
            }));
        }

        return $ips->filter();
    }

    /**
     * @throws InvalidIpException
     */
    private function parseIp(string $ipAddressAddr): IP|IPv4|IPv6|null
    {
        // mis-formatted showing in dot notation
        if (str_contains($ipAddressAddr, '.')) {
            $cleanSnmpIp = implode('.', array_slice(explode('.', ltrim($ipAddressAddr, '.')), 0, 16));

            return IPv6::fromSnmpString($cleanSnmpIp);
        }

        $cleanHexIp = trim(substr($ipAddressAddr, 0, strrpos($ipAddressAddr, '%') ?: null), '"');

        return IPv6::fromHexString($cleanHexIp);
    }

    /**
     * @param  array<string, mixed>  $snmpRowData
     */
    private function parsePrefixLen(array $snmpRowData, string $ipAddressAddrType, IP $ip, string $context_name, ?array &$prefixOrigins): int
    {
        $prefix = $snmpRowData['IP-MIB::ipAddressPrefix'] ?? '';

        // prefix len is the last index of the ipAddressPrefixTable, fetch it from the pointer
        if (str_contains($prefix, '.')) {
            return (int) substr($prefix, strrpos($prefix, '.') + 1);
        }

        if (preg_match('/]\[(\d{1,3})]$/', $prefix, $prefix_match)) {
            return (int) $prefix_match[1];
        }

        // try IP-MIB::ipAddressPrefixTable to get the prefix length
        if (isset($snmpRowData['IP-MIB::ipAddressIfIndex'])) {
            $prefixOrigins ??= SnmpQuery::context($context_name)->cache()->walk('IP-MIB::ipAddressPrefixOrigin')->table(4); // walk this and parse from index
            $longestPrefixLen = 0;
            foreach ($prefixOrigins[$snmpRowData['IP-MIB::ipAddressIfIndex']][$ipAddressAddrType] ?? [] as $prefix => $prefixData) {
                foreach (array_keys($prefixData) as $prefixLen) {
                    try {
                        // broken output, parse from raw index
                        if ($prefixLen === 'IP-MIB::ipAddressPrefixOrigin') {
                            if (preg_match('/^\.(?<ip>.+)\.(?<prefix_len>\d{1,3})$/', (string) $prefix, $prefix_match)) {
                                $prefix = $prefix_match['ip'];
                                $prefixLen = (int) $prefix_match['prefix_len'];
                            }
                        }

                        if ($ip->inNetwork($this->parseIp($prefix)->getNetwork($prefixLen))) {
                            $longestPrefixLen = max($longestPrefixLen, (int) $prefixLen);
                        }
                    } catch (InvalidIpException) {
                        // ignore failures, the result is 0 if no matches found
                        Log::debug("Failed to parse ipv6 prefix: $prefix");
                    }
                }
            }

            return $longestPrefixLen;
        }

        return 0;
    }
}
