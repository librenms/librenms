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
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Interfaces\OspfContext;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery, OspfContext
{
    /**
     * The NT board serves its ports in the ihub or the shub context, some ISAMs have neither.
     * Record which one, so polling never waits for a context the device does not have.
     */
    public function discoverHubContext(): string
    {
        $device = $this->getDevice();
        $lost = null;
        foreach (['ihub', 'shub'] as $context) {
            $response = SnmpQuery::context($context)->next('IF-MIB::ifDescr');
            if ($response->value('IF-MIB::ifDescr') !== '') {
                $device->setAttrib('ports_hub_context', $context);

                return $context;
            }
            if ($context === $device->getAttrib('ports_hub_context')) {
                $lost = $response;
            }
        }

        // A known hub that times out may be back later, stop here to keep its ports
        $lost?->throwIfConnectionError();
        $device->setAttrib('ports_hub_context', '');

        return '';
    }

    public function hubContext(): string
    {
        return $this->getDevice()->getAttrib('ports_hub_context', 'ihub');
    }

    protected function discoverPortData(): array
    {
        $rows = parent::discoverPortData();
        $hub = $this->discoverHubContext();
        if ($hub !== '') {
            $rows = array_replace_recursive($rows, $this->discoverIfMib($hub));
        }

        return $this->addCustomerAliases($rows);
    }

    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);
        $hub = $this->hubContext();
        if ($hub !== '') {
            try {
                $rows = array_replace_recursive($rows, $this->pollIfMib($ports, $hub));
            } catch (DataSourceUnavailable|SnmpException) {
                // SNMPv3 rejects a missing context, before the first discovery it is unknown if the ISAM has the ihub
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
        $ips = parent::discoverIpv4Addresses();

        if (! in_array('ihub', $this->getDevice()->getVrfContexts(), true)) {
            try {
                $ips = $ips->merge($this->discoverIpMibIpv4Addresses('ihub'));
            } catch (SnmpConnectionException $e) {
                // not every NT has the ihub context
                Log::debug('SNMP context ihub did not answer: ' . $e->getMessage());
            }
        }

        foreach ($ips->where('context_name', 'ihub') as $ip) {
            $ip->context_name = '';
        }

        return $ips;
    }
}
