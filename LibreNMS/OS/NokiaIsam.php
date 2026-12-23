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

use App\Models\Ipv4Address;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery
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
     * ISAM keeps its IP interfaces in the ihub context (like its NT ports), the default context only has 127.x
     *
     * @return Collection<int, Ipv4Address>
     */
    public function discoverIpv4Addresses(): Collection
    {
        $ips = parent::discoverIpv4Addresses();

        if (! in_array('ihub', $this->getDevice()->getVrfContexts(), true)) {
            try {
                $ips = $ips->merge($this->discoverIpMibIpv4ContextAddresses('ihub')->filter());
            } catch (DataSourceUnavailable $dataSourceUnavailable) {
                // not every NT has the ihub context
                Log::debug('SNMP context ihub did not answer: ' . $dataSourceUnavailable->getMessage());
            }
        }

        $ips->where('context_name', 'ihub')->each(fn (Ipv4Address $ip): string => $ip->context_name = '');

        return $ips;
    }
}
