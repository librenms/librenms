<?php

/**
 * EltexMes23xx.php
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
 * @copyright  2022 PipoCanaja
 * @author     PipoCanaja
 * @author     Peca Nesovanovic
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\EntPhysical;
use App\Models\Ipv6Address;
use App\Models\PortPoe;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\OS\Shared\Radlan;
use LibreNMS\OS\Traits\EntityMib;
use LibreNMS\OS\Traits\MarvellPowerEthernet;
use LibreNMS\Util\IPv6;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class EltexMes23xx extends Radlan implements TransceiverDiscovery, Ipv6AddressDiscovery, PoeDiscovery, PoePolling
{
    use MarvellPowerEthernet;
    use EntityMib {
        EntityMib::discoverEntityPhysical as discoverBaseEntityPhysical;
    }

    protected function useEntLogicalIndexAsIfIndex(): bool
    {
        return false;
    }

    public function discoverEntityPhysical(): Collection
    {
        $inventory = $this->discoverBaseEntityPhysical();

        // add SFPs
        $trans = SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverInfoTable')->table(1);
        $switchIndex = $inventory->where('entPhysicalDescr', 'switch processor')->value('entPhysicalIndex'); // containedIn
        $map = array_flip($this->getIfIndexEntPhysicalMap()); // map ifindex -> entphy index

        foreach ($trans as $ifIndex => $data) {
            $relPos = $inventory->where('entPhysicalIndex', $map[$ifIndex])->value('entPhysicalParentRelPos');
            $inventory->push(new EntPhysical([
                'entPhysicalIndex' => $map[$ifIndex],
                'entPhysicalDescr' => $data['eltPhdTransceiverInfoType'],
                'entPhysicalClass' => 'sfp-cage',
                'entPhysicalName' => strtoupper((string) $data['eltPhdTransceiverInfoConnectorType']),
                'entPhysicalModelName' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoPartNumber'] ?? null),
                'entPhysicalSerialNum' => $data['eltPhdTransceiverInfoSerialNumber'] ?? null,
                'entPhysicalMfgName' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoVendorName'] ?? null),
                'entPhysicalHardwareRev' => $data['eltPhdTransceiverInfoVendorRev'],
                'entPhysicalAlias' => $data['eltPhdTransceiverInfoComplianceCode'],
                'entPhysicalIsFRU' => 'true',
                'entPhysicalVendorType' => 'zeroDotZero',
                'entPhysicalContainedIn' => $switchIndex,
                'entPhysicalParentRelPos' => $relPos,
                'ifIndex' => $ifIndex,
            ]));
        }

        return $inventory;
    }

    public function discoverTransceivers(): Collection
    {
        $map = array_flip($this->getIfIndexEntPhysicalMap()); // map ifindex -> entphy index

        return SnmpQuery::hideMib()->enumStrings()->cache()->walk('ELTEX-MES-PHYSICAL-DESCRIPTION-MIB::eltPhdTransceiverInfoTable')
            ->mapTable(fn ($data, $ifIndex): Transceiver => new Transceiver([
                'port_id' => PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'connector' => $data['eltPhdTransceiverInfoConnectorType'] ? strtoupper((string) $data['eltPhdTransceiverInfoConnectorType']) : null,
                'distance' => $data['eltPhdTransceiverInfoTransferDistance'] ?? null,
                'model' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoPartNumber'] ?? null),
                'revision' => $data['eltPhdTransceiverInfoVendorRev'] ?? null,
                'serial' => $data['eltPhdTransceiverInfoSerialNumber'] ?? null,
                'vendor' => StringHelpers::decodeSnmpHexText($data['eltPhdTransceiverInfoVendorName'] ?? null),
                'wavelength' => $data['eltPhdTransceiverInfoWaveLength'] ?? null,
                'type' => $data['eltPhdTransceiverInfoComplianceCode'],
                'entity_physical_index' => $map[$ifIndex],
            ]));
    }

    public function discoverIpv6Addresses(): Collection
    {
        $ips = new Collection;

        $ips = $ips->merge(SnmpQuery::enumStrings()->walk([
            'IP-MIB::ipAddressIfIndex.ipv6',
            'RADLAN-IPv6::rlIpAddressTable',
        ])->mapTable(function ($data, $addrType, $address = '') {
            if ($addrType == 'ipv6') {
                try {
                    $ip = IPv6::fromHexString($address);

                    return new Ipv6Address([
                        'ipv6_address' => $ip->uncompressed(),
                        'ipv6_compressed' => $ip->compressed(),
                        'ipv6_prefixlen' => $data['RADLAN-IPv6::rlIpAddressPrefixLength'] ?? '',
                        'ipv6_origin' => $data['RADLAN-IPv6::rlIpAddressType'] ?? 'unknown',
                        'port_id' => PortCache::getIdFromIfIndex($data['IP-MIB::ipAddressIfIndex'], $this->getDevice()),
                    ]);
                } catch (InvalidIpException $e) {
                    Log::error('Failed to parse IP: ' . $e->getMessage());

                    return null;
                }
            }
        }));

        return $ips->filter();
    }

    /**
     * @return Collection<int|string, PortPoe>
     */
    public function pollPoe(): Collection
    {
        return $this->pollMarvellPoe('MARVELL-POE-MIB');
    }
}
