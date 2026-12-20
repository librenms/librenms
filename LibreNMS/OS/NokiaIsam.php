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
use LibreNMS\Exceptions\SnmpException;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Util\IPv4;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery
{
    /** The NT board serves its ports in the ihub context, or with an SHUB in the shub context. Some ISAMs have neither. */
    private const array HUB_CONTEXTS = ['ihub', 'shub'];

    protected function discoverPortData(): array
    {
        $rows = parent::discoverPortData();
        // Check once at discovery so polling only asks the context that has the ports.
        $found = false;
        foreach (self::HUB_CONTEXTS as $context) {
            $hubRows = [];
            if (! $found) {
                try {
                    $hubRows = $this->discoverIfMib($context);
                } catch (DataSourceUnavailable|SnmpException $e) {
                    $this->throwUnlessMissingContext($e);
                }
            }
            if ($hubRows === []) {
                if ($this->getDevice()->getAttrib("ports_if_mib_{$context}_interfaces") !== '0') {
                    $this->getDevice()->setAttrib("ports_if_mib_{$context}_interfaces", '0');
                }

                continue;
            }
            $found = true;
            foreach ($hubRows as $index => $hubRow) {
                $rows[$index] = $hubRow + ($rows[$index] ?? []);
            }
        }

        return $this->addCustomerAliases($rows);
    }

    protected function pollPortData(Collection $ports): array
    {
        $rows = parent::pollPortData($ports);
        foreach (self::HUB_CONTEXTS as $context) {
            $interfaces = $this->getDevice()->getAttrib("ports_if_mib_{$context}_interfaces");
            if ($interfaces === '0') {
                continue;
            }
            $hubRows = [];
            try {
                $hubRows = $this->pollIfMib($ports, $context);
            } catch (DataSourceUnavailable|SnmpException $e) {
                $this->throwUnlessMissingContext($e);
            }
            foreach ($hubRows as $index => $hubRow) {
                $rows[$index] = $hubRow + ($rows[$index] ?? []);
            }
            // Before the first discovery nothing is recorded, so try the shub when the ihub gives nothing.
            if ($hubRows !== [] || $interfaces !== null) {
                break;
            }
        }

        return $this->getDevice()->polling()->snmp()->portAssociationMode === 'ifAlias'
            ? $this->addCustomerAliases($rows)
            : $rows;
    }

    /**
     * A context the ISAM does not have times out on SNMPv2c, SNMPv3 rejects it.
     * Rethrow other errors, so they do not retire the hub ports.
     */
    private function throwUnlessMissingContext(DataSourceUnavailable|SnmpException $e): void
    {
        if ($e instanceof SnmpException && ! str_contains($e->getMessage(), 'Bad context specified')) {
            throw $e;
        }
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
