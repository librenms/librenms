<?php

/*
 * Xos.php
 *
 * -Description-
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Port;
use App\Models\PortVlan;
use App\Models\Vlan;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\Neighbors\Neighbor;
use LibreNMS\Discovery\Neighbors\PortFinder;
use LibreNMS\Interfaces\Discovery\NeighborPortResolution;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Discovery\VlanPortDiscovery;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Xos extends Shared\Extreme implements NeighborPortResolution, VlanDiscovery, VlanPortDiscovery
{
    private const string VLAN_DESCR = 'EXTREME-VLAN-MIB::extremeVlanIfDescr';
    private const string VLAN_ID = 'EXTREME-VLAN-MIB::extremeVlanIfVlanId';
    private const string TAGGED = 'EXTREME-VLAN-MIB::extremeVlanOpaqueTaggedPorts';
    private const string UNTAGGED = 'EXTREME-VLAN-MIB::extremeVlanOpaqueUntaggedPorts';

    /**
     * XOS advertises ports as slot:port (or just port when standalone), the ifIndex is slot * 1000 + port
     */
    public function findNeighborPort(Neighbor $neighbor, PortFinder $ports): ?Port
    {
        if (! preg_match('/^(?:(\d+):)?(\d+)$/', $neighbor->portId, $matches)) {
            return null;
        }

        $slot = (int) ($matches[1] ?: 1);

        return $ports->byIfIndex($slot * 1000 + (int) $matches[2]);
    }

    /**
     * Sensors in a port are named by the port
     */
    protected function entitySensorDescr(int $index, array $entities): string
    {
        $parent = SnmpQuery::cache()->walk('ENTITY-MIB::entPhysicalContainedIn')->pluck()[$index] ?? null;
        $alias = SnmpQuery::cache()->numeric()->walk('ENTITY-MIB::entAliasMappingIdentifier')->values()[".1.3.6.1.2.1.47.1.3.2.1.2.$parent.0"] ?? '';

        if ($parent && preg_match('/^\.1\.3\.6\.1\.2\.1\.2\.2\.1\.1\.(\d+)$/', (string) $alias, $matches)) {
            $ifName = SnmpQuery::cache()->walk('IF-MIB::ifName')->pluck()[$matches[1]] ?? '';

            return ucwords($ifName . ' ' . str_replace(' Sensor', '', $entities[$index]['entPhysicalDescr'] ?? ''));
        }

        return parent::entitySensorDescr($index, $entities);
    }

    public function discoverVlans(): Collection
    {
        // Older EXOS releases do not implement Q-BRIDGE-MIB
        if (($QBridgeMibVlans = parent::discoverVlans())->isNotEmpty()) {
            return $QBridgeMibVlans;
        }

        return SnmpQuery::walk([self::VLAN_DESCR, self::VLAN_ID])
            ->mapTable(fn ($row, $vlanIfIndex) => new Vlan([
                'vlan_vlan' => $row[self::VLAN_ID] ?? null,
                'vlan_name' => $row[self::VLAN_DESCR] ?? null,
                'vlan_domain' => 1,
                'vlan_type' => null,
            ]))
            ->filter(fn (Vlan $vlan) => $vlan->vlan_vlan !== null)
            ->values();
    }

    public function discoverVlanPorts(Collection $vlans): Collection
    {
        if (($QBridgeMibPorts = parent::discoverVlanPorts($vlans))->isNotEmpty()) {
            return $QBridgeMibPorts;
        }

        // VLAN ifIndex => 802.1Q VLAN ID
        $vlanIds = SnmpQuery::walk(self::VLAN_ID)->table(1);
        // VLAN ifIndex => stack slot => port bitmaps
        $opaque = SnmpQuery::walk([self::TAGGED, self::UNTAGGED])->table(2);

        $ports = collect();

        foreach ($opaque as $vlanIfIndex => $slots) {
            $vlan = $vlanIds[$vlanIfIndex][self::VLAN_ID] ?? null;
            if ($vlan === null) {
                continue;
            }

            foreach ($slots as $slot => $bitmaps) {
                foreach ([self::TAGGED => 0, self::UNTAGGED => 1] as $oid => $untagged) {
                    foreach (StringHelpers::bitsToIndices($bitmaps[$oid] ?? '') as $port) {
                        // XOS ifIndex is slot * 1000 + port
                        $ifIndex = ((int) $slot * 1000) + $port;

                        $ports->push(new PortVlan([
                            'vlan' => $vlan,
                            'baseport' => $this->bridgePortFromIfIndex($ifIndex) ?: $ifIndex,
                            'untagged' => $untagged,
                            'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDeviceId()) ?? 0,
                        ]));
                    }
                }
            }
        }

        return $ports;
    }
}
