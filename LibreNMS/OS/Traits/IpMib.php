<?php

namespace LibreNMS\OS\Traits;

use App\Facades\PortCache;
use App\Models\Ipv4Address;
use App\Models\Ipv6Address;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Util\IP;
use LibreNMS\Util\IPv4;
use LibreNMS\Util\IPv6;
use SnmpQuery;

trait IpMib
{
    public function discoverIpv4Addresses(): Collection
    {
        return collect($this->getDevice()->getVrfContexts())
            ->flatMap(fn (string $context): Collection => $this->discoverIpMibIpv4Addresses($context));
    }

    /**
     * @return Collection<int, Ipv4Address>
     *
     * @throws SnmpConnectionException
     */
    protected function discoverIpMibIpv4Addresses(string $context_name): Collection
    {
        $device = $this->getDevice();

        return SnmpQuery::context($context_name)->allowUnordered()->walk([
            'IP-MIB::ipAdEntAddr',
            'IP-MIB::ipAdEntIfIndex',
            'IP-MIB::ipAdEntNetMask',
        ])->throwIfConnectionError()->mapTable(function (array $data, int|string $ipAddr = '') use ($context_name, $device): ?Ipv4Address {
            // on some devices, the index is broken, so prefer ipAdEntAddr
            $addr = $data['IP-MIB::ipAdEntAddr'] ?? '';
            if (! IPv4::isValid($addr)) {
                $addr = $ipAddr;
            }

            if (! IPv4::isValid($addr)) {
                return null;
            }

            return new Ipv4Address([
                'port_id' => PortCache::getIdFromIfIndex($data['IP-MIB::ipAdEntIfIndex'] ?? 0, $device),
                'ipv4_address' => $addr,
                'ipv4_prefixlen' => $data['IP-MIB::ipAdEntNetMask'] ?? '',
                'context_name' => $context_name,
            ]);
        })->filter();
    }

    public function discoverIpv6Addresses(): Collection
    {
        $ips = collect($this->getDevice()->getVrfContexts())
            ->flatMap(fn (string $context): Collection => $this->discoverIpMibIpv6Addresses($context));

        return $ips->isNotEmpty() ? $ips : $this->discoverIpv6MibAddresses();
    }

    /**
     * @return Collection<int, Ipv6Address>
     *
     * @throws SnmpConnectionException
     */
    private function discoverIpMibIpv6Addresses(string $context_name): Collection
    {
        $device = $this->getDevice();
        $prefixOrigins = null; // only walked if a row needs it

        $response = SnmpQuery::context($context_name)->enumStrings()->walk('IP-MIB::ipAddressTable')->throwIfConnectionError();

        return $response->mapTable(function ($data, $ipAddressAddrType, $ipAddressAddr = '') use ($context_name, $device, &$prefixOrigins): ?Ipv6Address {
            if (! in_array($ipAddressAddrType, ['ipv6', 'ipv6z'])) {
                return null;
            }

            try {
                Log::debug("Attempting to parse $ipAddressAddr");
                $ifIndex = $data['IP-MIB::ipAddressIfIndex'] ?? 0;
                $ip = $this->parseIpMibIpv6Address($ipAddressAddr);

                return new Ipv6Address([
                    'port_id' => PortCache::getIdFromIfIndex($ifIndex, $device),
                    'ipv6_address' => $ip->uncompressed(),
                    'ipv6_compressed' => $ip->compressed(),
                    'ipv6_prefixlen' => $this->parseIpMibIpv6PrefixLen($data, $ipAddressAddrType, $ip, $context_name, $prefixOrigins),
                    'ipv6_origin' => $data['IP-MIB::ipAddressOrigin'] ?? 'unknown',
                    'context_name' => $context_name,
                ]);
            } catch (InvalidIpException $invalidIpException) {
                Log::error('Failed to parse IP: ' . $invalidIpException->getMessage());

                return null;
            }
        })->filter();
    }

    /**
     * Discover addresses from the legacy IPv6-MIB, only read in the default context.
     *
     * Some agents add a length subidentifier to the fixed-length IPv6 address index.
     * Some FS switches return an ASCII IPv6 address with its CIDR prefix.
     *
     * @return Collection<int, Ipv6Address>
     *
     * @throws SnmpConnectionException
     */
    private function discoverIpv6MibAddresses(): Collection
    {
        $device = $this->getDevice();

        return SnmpQuery::numericIndex()->enumStrings()->walk([
            'IPV6-MIB::ipv6AddrPfxLength',
            'IPV6-MIB::ipv6AddrType',
        ])->throwIfConnectionError()->mapTable(function (array $data, string $ipv6IfIndex = '0', string ...$ipv6AddrIndex) use ($device): ?Ipv6Address {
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

                $origin = match ($data['IPV6-MIB::ipv6AddrType'] ?? null) {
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
                    'context_name' => '',
                ]);
            } catch (InvalidIpException $invalidIpException) {
                Log::error('Failed to parse IP: ' . $invalidIpException->getMessage());

                return null;
            }
        })->filter();
    }

    /**
     * @throws InvalidIpException
     */
    private function parseIpMibIpv6Address(string $ipAddressAddr): IP|IPv4|IPv6|null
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
    private function parseIpMibIpv6PrefixLen(array $snmpRowData, string $ipAddressAddrType, IP $ip, string $context_name, ?array &$prefixOrigins): int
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
            $prefixOrigins ??= SnmpQuery::context($context_name)->cache()->walk('IP-MIB::ipAddressPrefixOrigin')->throwIfConnectionError()->table(4); // walk this and parse from index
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

                        if ($ip->inNetwork($this->parseIpMibIpv6Address($prefix)->getNetwork($prefixLen))) {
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
