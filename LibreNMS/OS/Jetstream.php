<?php

/**
 * Jetstream.php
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @link       http://librenms.org
 *
 * @copyright  2025 Peca Nesovanovic
 * @copyright  2025 Tony Murray
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Ipv6Address;
use App\Models\PortPoe;
use App\Models\PortVlan;
use App\Models\Route;
use App\Models\Vlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\NeighborParser;
use LibreNMS\Discovery\Neighbors\PortFinder;
use LibreNMS\Enum\LldpPortIdSubtype;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Discovery\RouteDiscovery;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Discovery\VlanPortDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS;
use LibreNMS\Util\IPv6;
use SnmpQuery;

class Jetstream extends OS implements Ipv6AddressDiscovery, RouteDiscovery, VlanDiscovery, VlanPortDiscovery, PoeDiscovery, PoePolling
{
    private ?PortFinder $portFinder = null;

    public function discoverIpv6Addresses(): Collection
    {
        $ips = SnmpQuery::allowUnordered()->enumStrings()->walk('TPLINK-IPV6ADDR-MIB::ipv6ParaConfigAddrTable')->throwIfConnectionError()
            ->mapTable(function ($data, $ipv6ParaConfigIfIndex, $ipv6ParaConfigAddrType, $ipv6ParaConfigSourceType, $ipv6ParaConfigAddress): ?Ipv6Address {
                try {
                    $ip = IPv6::fromHexString($data['TPLINK-IPV6ADDR-MIB::ipv6ParaConfigAddress']);

                    // map to IP-MIB origin
                    $origin = match ($ipv6ParaConfigSourceType) {
                        'assignedIp' => 'manual',
                        'autoIp', 'assignedEUI64Ip', 'assignedLinklocalIp', 'negotiate' => 'linklayer',
                        'dhcpv6' => 'dhcp',
                        default => 'other',
                    };

                    return new Ipv6Address([
                        'ipv6_address' => $ip->uncompressed(),
                        'ipv6_compressed' => $ip->compressed(),
                        'ipv6_prefixlen' => $data['TPLINK-IPV6ADDR-MIB::ipv6ParaConfigPrefixLength'] ?? '',
                        'ipv6_origin' => $origin,
                        'port_id' => PortCache::getIdFromIfIndex($ipv6ParaConfigIfIndex, $this->getDevice()),
                        'context_name' => '',
                    ]);
                } catch (InvalidIpException $invalidIpException) {
                    Log::error('Failed to parse IP: ' . $invalidIpException->getMessage());

                    return null;
                }
            })->filter();

        return $ips->isNotEmpty() ? $ips : parent::discoverIpv6Addresses();
    }

    public function discoverRoutes(): Collection
    {
        $routes = new Collection;
        $routes = $routes->merge(SnmpQuery::hideMib()->walk(['TPLINK-STATICROUTE-MIB::tpStaticRouteConfigTable'])
        ->mapTable(function ($data): ?Route {
            // iterface name "vlan[xxx]" where xxx=ifIndex
            if (preg_match('/^vlan([\d]+)$/i', (string) $data['tpStaticRouteItemInterfaceName'], $intName)) { //other TP-LINKs
                $metric = $data['tpStaticRouteItemDistance'];
            } else {
                preg_match('/^vlan([\d]+)$/i', (string) $data['tpStaticRouteItemDistance'], $intName); //T1600g-28TS wrong data, swapped distance/name fields
                $metric = $data['tpStaticRouteItemInterfaceName'];
            }

            if (! empty($intName)) {
                $ifIndex = $intName[1];

                return new Route([
                    'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDeviceId()) ?? 0,
                    'context_name' => '',
                    'inetCidrRouteIfIndex' => $ifIndex,
                    'inetCidrRouteType' => 3,
                    'inetCidrRouteProto' => 4,
                    'inetCidrRouteNextHopAS' => 0,
                    'inetCidrRouteMetric1' => $data['tpIPv6StaticRouteItemDistance'] ?? 0,
                    'inetCidrRouteDestType' => 'ipv4',
                    'inetCidrRouteDest' => $data['tpStaticRouteItemDesIp'] ?? '',
                    'inetCidrRouteNextHopType' => 'ipv4',
                    'inetCidrRouteNextHop' => $data['tpStaticRouteItemNextIp'] ?? '',
                    'inetCidrRoutePolicy' => 'zeroDotZero.' . $ifIndex,
                    'inetCidrRoutePfxLen' => $data['tpStaticRouteItemMask'] ?? '',
                ]);
            }

            return null;
        }));

        $routes = $routes->merge(SnmpQuery::hideMib()->walk(['TPLINK-IPV6STATICROUTE-MIB::tpIPv6StaticRouteConfigTable'])
        ->mapTable(function ($data): ?Route {
            // iterface name "vlan[xxx]" where xxx=ifIndex
            if (preg_match('/^vlan([\d]+)$/i', (string) $data['tpIPv6StaticRouteItemInterfaceName'], $intName)) { //other TP-LINKs
                $metric = $data['tpIPv6StaticRouteItemDistance'];
            } else {
                preg_match('/^vlan([\d]+)$/i', (string) $data['tpIPv6StaticRouteItemDistance'], $intName); //T1600g-28TS wrong data, swapped distance/name fields
                $metric = $data['tpIPv6StaticRouteItemInterfaceName'];
            }
            if (! empty($intName)) {
                $ifIndex = $intName[1];

                return new Route([
                    'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDeviceId()) ?? 0,
                    'context_name' => '',
                    'inetCidrRouteIfIndex' => $ifIndex,
                    'inetCidrRouteType' => 3,
                    'inetCidrRouteProto' => 4,
                    'inetCidrRouteNextHopAS' => 0,
                    'inetCidrRouteMetric1' => $metric,
                    'inetCidrRouteDestType' => 'ipv6',
                    'inetCidrRouteDest' => $data['tpIPv6StaticRouteItemDesIp'] ?? '',
                    'inetCidrRouteNextHopType' => 'ipv6',
                    'inetCidrRouteNextHop' => $data['tpIPv6StaticRouteItemNexthop'] ?? '',
                    'inetCidrRoutePolicy' => 'zeroDotZero.' . $ifIndex,
                    'inetCidrRoutePfxLen' => $data['tpIPv6StaticRouteItemPrefixLen'] ?? '',
                ]);
            }

            return null;
        }));

        return $routes->filter();
    }

    public function discoverVlans(): Collection
    {
        if (($QBridgeMibVlans = parent::discoverVlans())->isNotEmpty()) {
            return $QBridgeMibVlans;
        }

        return SnmpQuery::cache()->walk('TPLINK-DOT1Q-VLAN-MIB::vlanConfigTable')
            ->mapTable(fn ($data, $vlan_id): Vlan => new Vlan([
                'vlan_vlan' => $vlan_id,
                'vlan_domain' => 1,
                'vlan_name' => $data['TPLINK-DOT1Q-VLAN-MIB::dot1qVlanDescription'],
            ]));
    }

    public function discoverVlanPorts(Collection $vlans): Collection
    {
        $ports = parent::discoverVlanPorts($vlans); // Q-BRIDGE-MIB
        if ($ports->isNotEmpty()) {
            return $ports;
        }

        $vlanPortConfigTable = SnmpQuery::walk('TPLINK-DOT1Q-VLAN-MIB::vlanPortConfigTable')->table(1);
        foreach ($vlanPortConfigTable as $ifIndex => $data) {
            $portConfig[$data['TPLINK-DOT1Q-VLAN-MIB::vlanPortNumber']] = $ifIndex;
        }

        $vlanConfigTable = SnmpQuery::cache()->walk('TPLINK-DOT1Q-VLAN-MIB::vlanConfigTable')->table(1);
        foreach ($vlanConfigTable as $vlan_id => $data) {
            $types = ['TPLINK-DOT1Q-VLAN-MIB::vlanTagPortMemberAdd' => 0, 'TPLINK-DOT1Q-VLAN-MIB::vlanUntagPortMemberAdd' => 1];
            foreach ($types as $type => $tag) {
                $expand = $this->jetstreamExpand($data[$type] ?? []);
                foreach ($expand as $port) {
                    $ifIndex = $portConfig[$port] ?? 0;
                    $ports->push(new PortVlan([
                        'vlan' => $vlan_id,
                        'baseport' => $this->bridgePortFromIfIndex($ifIndex),
                        'untagged' => $tag,
                        'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDeviceId()) ?? 0, // ifIndex from device
                    ]));
                }
            }
        }

        return $ports;
    }

    /**
     * @return string[]
     */
    private function jetstreamExpand($var): array
    {
        $result = [];

        preg_match_all('#(LAG|\d+/\d+/)(\d+)(?:-(\d+))?#', (string) $var, $lags);

        foreach ($lags[2] as $index => $start) {
            $end = $lags[3][$index] ?: $start;
            for ($i = $start; $i <= $end; $i++) {
                $result[] = $lags[1][$index] . $i; //need to be in form LAGx or 1/0/x
            }
        }

        return $result;
    }

    protected function discoverLldpNeighbors(): Collection
    {
        $ports = $this->lldpLocalPorts();

        return SnmpQuery::hideMib()->walk('TPLINK-LLDPINFO-MIB::lldpNeighborInfoTable')
            ->mapTable(function (array $entry, $ifIndex, $neighborIndex = null) use ($ports): ?Neighbor {
                if ($neighborIndex === null) {
                    return null; // invalid index
                }

                $portIdSubtype = self::lldpPortIdSubtype($entry['lldpNeighborPortIdType'] ?? '');
                $managementIp = preg_replace('/^::(?=\d+\.\d+\.\d+\.\d+$)/', '', (string) ($entry['lldpNeighborManageIpAddr'] ?? '')); // ::169.254.2.1

                return new Neighbor(
                    protocol: 'lldp',
                    localPortId: ($ports->byName('gigabitEthernet ' . ($entry['lldpNeighborPortId'] ?? '')) ?? $ports->byIfIndex($ifIndex))?->port_id,
                    sysName: NeighborParser::parseName($entry['lldpNeighborDeviceName'] ?? ''),
                    sysDescr: NeighborParser::parseText($entry['lldpNeighborDeviceDescr'] ?? ''),
                    managementIp: in_array($managementIp, ['', '::', '0.0.0.0']) ? null : $managementIp,
                    chassisMac: str_contains(strtolower((string) ($entry['lldpNeighborChassisIdType'] ?? '')), 'mac') ? NeighborParser::parseMac($entry['lldpNeighborChassisId'] ?? '') : null,
                    portId: NeighborParser::parsePortId((string) ($entry['lldpNeighborPortIdDescr'] ?? ''), $portIdSubtype),
                    portIdSubtype: $portIdSubtype,
                    portDescr: NeighborParser::parseText($entry['lldpNeighborPortDescr'] ?? ''),
                    portMac: $portIdSubtype === LldpPortIdSubtype::MacAddress ? NeighborParser::parseMac($entry['lldpNeighborPortIdDescr'] ?? '') : null,
                );
            })->filter()->values();
    }

    /**
     * TP-Link reports the port id subtype as text
     */
    private static function lldpPortIdSubtype(string $type): LldpPortIdSubtype
    {
        return match (strtolower(trim($type))) {
            'interface alias' => LldpPortIdSubtype::InterfaceAlias,
            'port component' => LldpPortIdSubtype::PortComponent,
            'mac address' => LldpPortIdSubtype::MacAddress,
            'network address' => LldpPortIdSubtype::NetworkAddress,
            'interface name' => LldpPortIdSubtype::InterfaceName,
            'agent circuit id' => LldpPortIdSubtype::AgentCircuitId,
            default => LldpPortIdSubtype::Local,
        };
    }

    /**
     * @inheritDoc
     */
    protected function fdbBridgePorts(): array
    {
        $table = SnmpQuery::allowUnordered()->walk('Q-BRIDGE-MIB::dot1qTpFdbPort')->table(1);

        return array_map(fn (array $data): array => $this->fixFdbMacIndexes($data['Q-BRIDGE-MIB::dot1qTpFdbPort'] ?? []), $table) ?: parent::fdbBridgePorts();
    }

    protected function fdbPortId(int|string $bridgePort, int|string $vlan): ?int
    {
        // TP-Link JetStream: ifIndex = bridge port + 49152
        $port_id = PortCache::getIdFromIfIndex((int) $bridgePort + 49152, $this->getDeviceId());
        if ($port_id) {
            return $port_id;
        }

        // fallback: try name match (with and without space)
        $this->portFinder ??= PortFinder::forDevice($this->getDeviceId());

        return ($this->portFinder->byDescr('gigabitEthernet 1/0/' . $bridgePort) ?? $this->portFinder->byName('gigabitEthernet1/0/' . $bridgePort))->port_id ?? 0;
    }

    /**
     * @return Collection<int, PortPoe>
     */
    public function discoverPoe(): Collection
    {
        $supplies = $this->pollPoe();
        if ($supplies->isEmpty()) {
            return new Collection;
        }

        $poe = new Collection;
        foreach ($this->getDevice()->ports as $port) {
            // supplies are indexed by the last number of the port name
            if (preg_match('#^[a-z]+ethernet \d+/\d+/(\d+)(?: : [a-z]+)?$#i', (string) $port->ifDescr, $matches) && $supplies->has($matches[1])) {
                $poe->push($supplies->get($matches[1])->replicate()->fill(['port_id' => $port->port_id, 'poe_index' => $matches[1]]));
            }
        }

        return $poe;
    }

    /**
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $supplies = SnmpQuery::walk([
            'TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePortStatus',
            'TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePowerStatus',
            'TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePowerLimit',
            'TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePower',
            'TPLINK-POWER-OVER-ETHERNET-MIB::tpPoeClass',
        ])->throwIfConnectionError()->valuesByIndex();

        return collect($supplies)->filter(fn (array $supply): bool => isset($supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePortStatus']))->map(fn (array $supply): PortPoe => new PortPoe([
            // reported in 0.1W
            'available' => isset($supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePowerLimit']) ? $supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePowerLimit'] / 10 : null,
            'consumption' => isset($supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePower']) ? $supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePower'] / 10 : null,
            'class' => match ($supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoeClass'] ?? null) {
                '0' => 0,
                '1' => 1,
                '2' => 2,
                '3' => 3,
                '4' => 4,
                default => null, // class-not-defined(7)
            },
            'status' => match ((string) ($supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePowerStatus'] ?? '')) {
                '' => null,
                '0' => PoeStatus::Off,
                '1' => PoeStatus::Starting,
                '2' => PoeStatus::On,
                '3' => PoeStatus::Overload,
                '4' => PoeStatus::ShortCircuit,
                '5' => PoeStatus::Nonstandard,
                '6' => PoeStatus::VoltageHigh,
                '7' => PoeStatus::VoltageLow,
                '8' => PoeStatus::HardwareFault,
                '9' => PoeStatus::OverTemperature,
                default => PoeStatus::Unknown,
            },
            'enabled' => match ((string) $supply['TPLINK-POWER-OVER-ETHERNET-MIB::tpPoePortStatus']) {
                '1' => true,
                '0' => false,
                default => null,
            },
        ]));
    }
}
