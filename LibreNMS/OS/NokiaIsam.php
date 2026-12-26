<?php

/**
 * NokiaIsam.php
 *
 * Nokia ISAM
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Bernhard Steinert
 * @author     Bernhard Steinert <bernhard@steinert.net>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Ipv4Address;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Interfaces\OspfContext;
use LibreNMS\Util\IPv4;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery, OspfContext
{
    protected function discoverPortData(): array
    {
        $rows = parent::discoverPortData();
        // Some ISAMs expose no ihub context. Check once at discovery so polling can skip it.
        $ihubRows = [];
        try {
            $ihubRows = $this->discoverIfMib('ihub');
        } catch (DataSourceUnavailable) {
        }
        if ($ihubRows === []) {
            if ($this->getDevice()->getAttrib('ports_if_mib_ihub_interfaces') !== '0') {
                $this->getDevice()->setAttrib('ports_if_mib_ihub_interfaces', '0');
            }
        } else {
            foreach ($ihubRows as $index => $ihubRow) {
                $rows[$index] = $ihubRow + ($rows[$index] ?? []);
            }
        }

        return $this->addCustomerAliases($rows);
    }

    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);
        if ($this->getDevice()->getAttrib('ports_if_mib_ihub_interfaces') !== '0') {
            try {
                foreach ($this->pollIfMib($ports, 'ihub') as $index => $ihubRow) {
                    $rows[$index] = $ihubRow + ($rows[$index] ?? []);
                }
            } catch (DataSourceUnavailable) {
            }
        }

        return $this->getDevice()->polling()->snmp()->portAssociationMode === 'ifAlias'
            ? $this->addCustomerAliases($rows)
            : $rows;
    }

    protected function cleanPortValues(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach ($row as $field => &$value) {
                if ((str_starts_with($field, 'IF-MIB::ifHC') || str_starts_with($field, 'ifHC'))
                    && is_string($value)
                    && preg_match('/^(?:[0-9a-f]{2} )+[0-9a-f]{2}$/i', $value)
                ) {
                    $value = (string) BigInteger::fromBase(str_replace(' ', '', $value), 16);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function addCustomerAliases(array $rows): array
    {
        foreach (array_intersect_key(SnmpQuery::walk('ITF-MIB-EXT::asamIfExtCustomerId')->throwIfFailed()->pluck(), $rows) as $index => $alias) {
            $rows[$index]['ifAlias'] = $alias;
        }

        return $rows;
    }

    /**
     * The ihub context has the OSPF-MIB of the default routing instance (like the IP interfaces), but not every NT has it
     *
     * @inheritDoc
     */
    public function getOspfContexts(): array
    {
        $device = $this->getDevice();
        // recorded by the port discovery, unknown until it ran
        $hub = $device->getAttrib('ports_hub_context', 'ihub');

        return $hub === 'ihub' && ! $device->vrfs->contains('context_name', 'ihub') ? ['', 'ihub'] : [''];
    }

    /**
     * ISAM keeps its IP interfaces in the ihub context (like its NT ports), the default context only has 127.x
     *
     * @return Collection<int, Ipv4Address>
     */
    public function discoverIpv4Addresses(): Collection
    {
        $device = $this->getDevice();
        $ips = new Collection;

        foreach (array_unique([...$device->getVrfContexts(), 'ihub']) as $context) {
            $response = SnmpQuery::context($context)->walk([
                'IP-MIB::ipAdEntAddr',
                'IP-MIB::ipAdEntIfIndex',
                'IP-MIB::ipAdEntNetMask',
            ]);
            if ($context === '') {
                $response->throwIfConnectionError();
            }

            $ips = $ips->merge($response->mapTable(function (array $data, int|string $ipAddr = '') use ($context, $device): ?Ipv4Address {
                $addr = (string) ($data['IP-MIB::ipAdEntAddr'] ?? '');
                if (! IPv4::isValid($addr)) {
                    $addr = (string) $ipAddr;
                }
                if (! IPv4::isValid($addr)) {
                    return null;
                }

                return new Ipv4Address([
                    'port_id' => PortCache::getIdFromIfIndex($data['IP-MIB::ipAdEntIfIndex'] ?? 0, $device),
                    'ipv4_address' => $addr,
                    'ipv4_prefixlen' => $data['IP-MIB::ipAdEntNetMask'] ?? '',
                    'context_name' => $context === 'ihub' ? '' : $context,
                ]);
            }));
        }

        return $ips->filter();
    }
}
