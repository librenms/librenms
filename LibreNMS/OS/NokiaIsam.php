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
use App\Models\Transceiver;
use Brick\Math\BigInteger;
use DateTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Exceptions\DataSourceUnavailable;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\Util\IPv4;
use SnmpQuery;

class NokiaIsam extends Generic implements Ipv4AddressDiscovery, TransceiverDiscovery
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

    /**
     * Adds the CLI names of slots and SFP cages and the shelf of the boards for the yaml, by their id.
     *
     * @param  array<string, array{data?: list<array<string, mixed>>}>  $yaml
     * @return array<string, array<int|string, mixed>>
     */
    protected function walkSensorYaml(array $yaml): array
    {
        $walked = parent::walkSensorYaml($yaml);

        $slotNames = $this->slotNames();
        $shelf = $this->shelfName();
        $boards = SnmpQuery::walk([
            'ASAM-EQUIP-MIB::eqptBoardContainerId',
            'ASAM-EQUIP-MIB::eqptBoardIfSlotId',
        ])->throwIfConnectionError()->table(1);
        foreach ($boards as $slot => $board) {
            $walked['nokiaIsamSlot'][$slot] = $slotNames[$slot] ?? $slot;
            $walked['nokiaIsamBoardGroup'][$slot] = '';
            if (isset($board['ASAM-EQUIP-MIB::eqptBoardContainerId'])) {
                $rack = $board['ASAM-EQUIP-MIB::eqptBoardContainerId'] >> 4; // holder id: rack << 4 | shelf
                $walked['nokiaIsamBoardGroup'][$slot] = $rack > 1 ? "Remote Shelf: $rack" : $shelf;
            }
        }

        $positionBased = $this->isPositionBased();
        foreach (($walked['SFP-MIB::sfpDiagRxPower'] ?? []) + ($walked['SFP-MIB::sfpDiagTxPower'] ?? []) as $index => $row) {
            $cage = (int) Str::after((string) $index, '.');
            $name = $this->cageName($cage);
            // existing sensor indexes only name the first four xfp cages
            $walked['nokiaIsamCageIndex'][$cage] = $cage >= 257 && $cage <= 260 ? $name : $cage;
            $walked['nokiaIsamCage'][$cage] = $positionBased ? $name : $walked['nokiaIsamCageIndex'][$cage];
        }

        return $walked;
    }

    /**
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $inventory = array_filter(
            SnmpQuery::enumStrings()->walk('SFP-MIB::sfpInvAvailable')->throwIfConnectionError()->valuesByIndex(),
            fn (array $row): bool => $row['SFP-MIB::sfpInvAvailable'] !== 'cageEmpty',
        );
        if ($inventory === []) {
            return new Collection;
        }

        // walking these columns times out on the ISAM, getting them works
        $oids = [];
        foreach (array_keys($inventory) as $index) {
            array_push($oids,
                "SFP-MIB::sfpInvFiberType.$index",
                "SFP-MIB::sfpInvAluPartNumber.$index",
                "SFP-MIB::sfpInvTxWavelength.$index",
                "SFP-MIB::sfpInvMfgName.$index",
                "SFP-MIB::sfpInvMfgOUICode.$index",
                "SFP-MIB::sfpInvMfgSerialNumber.$index",
                "SFP-MIB::sfpInvMfgDate.$index",
                "SFP-MIB::sfpInvSpecificalType.$index",
            );
        }
        SnmpQuery::enumStrings()->get($oids)->throwIfConnectionError()->valuesByIndex($inventory);

        $slotNames = $this->slotNames();

        return collect($inventory)->map(function (array $row, string $index) use ($slotNames): Transceiver {
            [$slot, $cage] = explode('.', $index);
            $row = array_diff($row, ['', 'not-available', 'not-applicable', 'sfpUnknown']);
            $date = DateTime::createFromFormat('!d/m/Y', $row['SFP-MIB::sfpInvMfgDate'] ?? '');
            // the ihub names the NT ports like the CLI, e.g. nt-a:xfp:1
            $ifName = isset($slotNames[$slot]) ? $slotNames[$slot] . $this->cageName((int) $cage) : null;

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfName($ifName, $this->getDevice()),
                'index' => $index,
                'entity_physical_index' => (int) "$slot$cage", // entPhysicalIndex of the dbm sensors
                'type' => $row['SFP-MIB::sfpInvSpecificalType'] ?? null,
                'vendor' => $row['SFP-MIB::sfpInvMfgName'] ?? null,
                'oui' => $row['SFP-MIB::sfpInvMfgOUICode'] ?? null,
                'model' => $row['SFP-MIB::sfpInvAluPartNumber'] ?? null,
                'serial' => $row['SFP-MIB::sfpInvMfgSerialNumber'] ?? null,
                'date' => $date ? $date->format('Y-m-d') : null,
                'ddm' => match ($row['SFP-MIB::sfpInvAvailable']) {
                    'noError' => true,
                    'cageDoesNotSupportA2', 'sfpDoesNotSupportA2' => false,
                    default => null,
                },
                'cable' => match ($row['SFP-MIB::sfpInvFiberType'] ?? null) {
                    'singleMode' => 'SM',
                    'multiMode' => 'MM',
                    default => null,
                },
                'wavelength' => ((int) ($row['SFP-MIB::sfpInvTxWavelength'] ?? 0)) ?: null, // "1490 nm"
            ]);
        })->values();
    }

    /**
     * CLI slot names by eqptSlotId, the MIB has no object for them. Tested on ISAM 7330/56/60/62
     *
     * @return array<int, string>
     */
    private function slotNames(): array
    {
        if (! $this->isPositionBased()) {
            return [
                4352 => 'acu:1/1/',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/1/',
                4356 => 'lt:1/1/2/',
                4357 => 'lt:1/1/3/',
                4358 => 'lt:1/1/4/',
                4359 => 'lt:1/1/5/',
                4360 => 'lt:1/1/6/',
                4361 => 'lt:1/1/7/',
                4362 => 'lt:1/1/8/',
            ];
        }

        $remoteShelves = [
            12545 => 'ctrl:3/1:',
            12547 => 'lt:3/1/1:',
            12548 => 'lt:3/1/2:',
            16641 => 'ctrl:4/1:',
            16643 => 'lt:4/1/1:',
            16644 => 'lt:4/1/2:',
            20737 => 'ctrl:5/1:',
            20739 => 'lt:5/1/1:',
            20740 => 'lt:5/1/2:',
            24833 => 'ctrl:6/1:',
            24835 => 'lt:6/1/1:',
            24836 => 'lt:6/1/2:',
            28929 => 'ctrl:7/1:',
            28931 => 'lt:7/1/1:',
            28932 => 'lt:7/1/2:',
        ];

        return match ($this->shelfType()) {
            'NFXS-B' => [
                4352 => 'ntio-1:',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/4:',
                4356 => 'lt:1/1/5:',
                4357 => 'lt:1/1/6:',
                4358 => 'lt:1/1/7:',
                4359 => 'lt:1/1/8:',
                4360 => 'lt:1/1/9:',
                4361 => 'lt:1/1/10:',
                4362 => 'lt:1/1/11:',
                4417 => 'vlt:1/1/63:',
                4418 => 'vlt:1/1/64:',
            ] + $remoteShelves,
            'NFXR-A' => [
                4353 => 'nt:',
                4355 => 'lt:1/1/1:',
                4356 => 'lt:1/1/2:',
            ] + $remoteShelves,
            'NFXS-F' => [
                4352 => 'acu:1/1:',
                4353 => 'nt-a:',
                4354 => 'nt-b:',
                4355 => 'lt:1/1/5:',
                4356 => 'lt:1/1/6:',
                4357 => 'lt:1/1/7:',
                4358 => 'lt:1/1/8:',
                4359 => 'lt:1/1/9:',
                4360 => 'lt:1/1/10:',
                4361 => 'lt:1/1/11:',
                4362 => 'lt:1/1/12:',
                4417 => 'vlt:1/1/63:',
                4418 => 'vlt:1/1/64:',
                4481 => 'eqptSlotId:4481', // unknown card type not listed by "show equipment slot"
            ] + $remoteShelves,
            'CFXR-A' => [
                4353 => 'nt:',
                4355 => 'lt:1/1/1:',
            ],
            default => [],
        };
    }

    private function shelfName(): string
    {
        return match ($this->shelfType()) {
            'NFXS-B' => 'Shelf: ISAM 7330',
            'NFXR-A' => 'Shelf: ISAM 7356',
            'NFXS-D' => 'Shelf: ISAM 7360 (FX-16)',
            'NFXS-E' => 'Shelf: ISAM 7360 (FX-8)',
            'NFXS-F' => 'Shelf: ISAM 7360 (FX-4)',
            'CFXR-A' => 'Shelf: ISAM 7362 (DF-16GW)',
            'CFXS-C' => 'Shelf: ISAM 7362 (SF-8GW)',
            default => 'Shelf:',
        };
    }

    private function shelfType(): string
    {
        return SnmpQuery::cache()->get('ASAM-EQUIP-MIB::eqptHolderActualType.17')->throwIfConnectionError()->value();
    }

    private function isPositionBased(): bool
    {
        return SnmpQuery::cache()->get('ASAM-SYSTEM-MIB::asamPortNumberingMethodSystem.0')->throwIfConnectionError()->value() === '2';
    }

    /**
     * CLI name of an SFP cage, SFP-MIB numbers them as cage type << 8 | faceplate number
     */
    private function cageName(int $cage): string
    {
        $number = $cage & 0xFF;

        return match ($cage >> 8) {
            0 => "sfp:$number",
            1 => "xfp:$number",
            2 => "qsfp:$number",
            default => (string) $cage,
        };
    }
}
