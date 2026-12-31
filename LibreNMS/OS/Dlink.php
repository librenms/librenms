<?php

/**
 * Dlink.php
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
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\PortPoe;
use App\Models\PortVlan;
use App\Models\Vlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Dlink extends \LibreNMS\OS implements PoeDiscovery, PoePolling
{
    public function discoverOS(Device $device): void
    {
        parent::discoverOS($device); // yaml

        if (! empty($device->hardware) && $rev = snmp_get($this->getDeviceArray(), '.1.3.6.1.2.1.16.19.3.0', '-Oqv')) {
            $device->hardware .= ' Rev. ' . $rev;
        }
    }

    /**
     * The DGS-1210 rev. F MIB declares dot1qVlanName as the index, but the switches use the VLAN ID.
     *
     * @return Collection<int, Vlan>
     */
    public function discoverVlans(): Collection
    {
        $vlans = parent::discoverVlans();
        if ($vlans->isNotEmpty() || ! $this->isDgs1210Fx()) {
            return $vlans;
        }

        return SnmpQuery::numericIndex()->walk('DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanName')->throwIfConnectionError()
            ->mapTable(fn (array $data, int|string $vlan_id): Vlan => new Vlan([
                'vlan_vlan' => $vlan_id,
                'vlan_domain' => 1,
                'vlan_name' => $data['DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanName'] ?? '',
            ]));
    }

    public function discoverVlanPorts(Collection $vlans): Collection
    {
        $ports = parent::discoverVlanPorts($vlans);
        if ($ports->isNotEmpty() || ! $this->isDgs1210Fx()) {
            return $ports;
        }

        $table = SnmpQuery::options('-OQUSbx')->walk([
            'DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanEgressPorts',
            'DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanUntaggedPorts',
        ])->throwIfConnectionError()->valuesByIndex();

        $ifIndexes = SnmpQuery::cache()->walk('BRIDGE-MIB::dot1dBasePortIfIndex')->throwIfConnectionError()->pluck();

        foreach ($table as $vlan_id => $data) {
            $untagged = StringHelpers::bitsToIndices($data['DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanUntaggedPorts'] ?? '');

            foreach (StringHelpers::bitsToIndices($data['DLINK-DGS-1210-Fx-SERIES-MIB::dot1qVlanEgressPorts'] ?? '') as $baseport) {
                $ports->push(new PortVlan([
                    'vlan' => $vlan_id,
                    'baseport' => $baseport,
                    'untagged' => in_array($baseport, $untagged) ? 1 : 0,
                    'port_id' => PortCache::getIdFromIfIndex($ifIndexes[$baseport] ?? null, $this->getDevice()),
                ]));
            }
        }

        return $ports;
    }

    /**
     * The PoE table is indexed by group (always 1) and port, which is the ifIndex.
     *
     * @return Collection<int, PortPoe>
     */
    public function discoverPoe(): Collection
    {
        if (! $this->isDgs1210Fx()) {
            return new Collection;
        }

        return $this->pollPoe()->map(fn (PortPoe $poe, int|string $index) => $poe->fill([
            'port_id' => PortCache::getIdFromIfIndex(Str::afterLast((string) $index, '.'), $this->getDevice()),
            'poe_index' => (string) $index,
        ]))->values();
    }

    /**
     * pethPsePortDetectionStatus is wrong on these switches: ports that deliver power are searching(2).
     * poePortClassification is N/A, Class 2 or 20.2(User Defined).
     *
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        $ports = SnmpQuery::walk([
            'DLINK-DGS-1210-Fx-SERIES-MIB::poePortSettingState',
            'DLINK-DGS-1210-Fx-SERIES-MIB::poePortPower',
            'DLINK-DGS-1210-Fx-SERIES-MIB::poePortClassification',
            'DLINK-DGS-1210-Fx-SERIES-MIB::poePortStatus',
        ])->throwIfConnectionError()->valuesByIndex();

        return collect($ports)->map(fn (array $port): PortPoe => new PortPoe([
            'consumption' => $port['DLINK-DGS-1210-Fx-SERIES-MIB::poePortPower'] ?? null,
            'class' => preg_match('/^Class (\d)/', $port['DLINK-DGS-1210-Fx-SERIES-MIB::poePortClassification'] ?? '', $matches) ? (int) $matches[1] : null,
            'status' => match ($port['DLINK-DGS-1210-Fx-SERIES-MIB::poePortStatus'] ?? null) {
                null => null,
                'POWER ON' => PoeStatus::On,
                'POWER OFF' => PoeStatus::Off,
                default => PoeStatus::Unknown,
            },
            'enabled' => match ($port['DLINK-DGS-1210-Fx-SERIES-MIB::poePortSettingState'] ?? null) {
                '1' => true,
                '2' => false,
                default => null,
            },
        ]));
    }

    private function isDgs1210Fx(): bool
    {
        return Str::startsWith($this->getDevice()->sysObjectID, '.1.3.6.1.4.1.171.10.153.');
    }
}
