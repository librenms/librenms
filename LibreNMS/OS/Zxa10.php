<?php

/**
 * Zxa10.php
 *
 * ZTE ZXA10 GPON OLT transceiver discovery.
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
 */

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use SnmpQuery;

class Zxa10 extends \LibreNMS\OS implements TransceiverDiscovery
{
    /**
     * ZXA10 exposes optical module data through two mutually exclusive tables.
     * C620/C650/C650E use zxAnOpticalModuleInfoTable, C300 the older
     * zxAnOpticalModuleMonTable. Both carry the same SFF inventory, so the two
     * paths differ only in object names.
     *
     * C300 answers on both branches, but the newer one is indexed with an
     * ifIndex numbering that does not match the ports, so rows without a
     * matching port are dropped.
     *
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        $transceivers = $this->discoverInfoTable();

        return $transceivers->isNotEmpty() ? $transceivers : $this->discoverMonTable();
    }

    /**
     * @return Collection<int, Transceiver>
     */
    private function discoverInfoTable(): Collection
    {
        return SnmpQuery::cache()->walk([
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorName',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorPn',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalModuleType',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVersionLevel',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorSn',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalFiberInterfaceType',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalFiberType',
            'ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalWavelength',
        ])->throwIfConnectionError()
            ->mapTable(function (array $data, int|string $ifIndex): ?Transceiver {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                $vendor = $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorName'] ?? null);
                $model = $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorPn'] ?? null);

                if (! $portId || ($vendor === null && $model === null)) {
                    return null; // no such port, or an empty cage
                }

                return new Transceiver([
                    'port_id' => (int) $portId,
                    'index' => $ifIndex,
                    'type' => $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalModuleType'] ?? null),
                    'vendor' => $vendor,
                    'model' => $model,
                    'revision' => $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVersionLevel'] ?? null),
                    'serial' => $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalVendorSn'] ?? null),
                    'connector' => $this->clean($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalFiberInterfaceType'] ?? null),
                    'cable' => $this->fibreType($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalFiberType'] ?? null),
                    'wavelength' => $this->sane($data['ZTE-AN-OPTICAL-MODULE-MIB::zxAnOpticalWavelength'] ?? null),
                    'ddm' => 1,
                    'entity_physical_index' => $ifIndex,
                ]);
            })->filter();
    }

    /**
     * @return Collection<int, Transceiver>
     */
    private function discoverMonTable(): Collection
    {
        return SnmpQuery::cache()->walk([
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalVenderName',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalVenderPn',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalModuleType',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalIfRate',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalVersionLevel',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalVendorSn',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalFiberInterfaceType',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalFiberType',
            'ZTE-AN-INTERFACE-MIB::zxAnOpticalWavelength',
        ])->throwIfConnectionError()
            ->mapTable(function (array $data, int|string $ifIndex): ?Transceiver {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                $vendor = $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalVenderName'] ?? null);
                $model = $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalVenderPn'] ?? null);

                if (! $portId || ($vendor === null && $model === null)) {
                    return null;
                }

                return new Transceiver([
                    'port_id' => (int) $portId,
                    'index' => $ifIndex,
                    'type' => $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalModuleType'] ?? null)
                        ?? $this->lineRate($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalIfRate'] ?? null),
                    'vendor' => $vendor,
                    'model' => $model,
                    'revision' => $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalVersionLevel'] ?? null),
                    'serial' => $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalVendorSn'] ?? null),
                    'connector' => $this->clean($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalFiberInterfaceType'] ?? null),
                    'cable' => $this->fibreType($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalFiberType'] ?? null),
                    'wavelength' => $this->sane($data['ZTE-AN-INTERFACE-MIB::zxAnOpticalWavelength'] ?? null),
                    'ddm' => 1,
                    'entity_physical_index' => $ifIndex,
                ]);
            })->filter();
    }

    /**
     * ZXA10 pads fixed-width strings with spaces and trailing NUL bytes, which
     * an agent may render as dots. Strip control characters and padding while
     * keeping a legitimate single trailing dot, as in "SUPERXON LTD.".
     */
    private function clean(mixed $value): ?string
    {
        $text = preg_replace('/[^\x20-\x7e]/', '', (string) $value);
        $text = trim(preg_replace('/(?:\s+\.+|\.{3,})$/', '', (string) $text));

        return ($text === '' || preg_match('/^[.\s]+$/', $text)) ? null : $text;
    }

    /**
     * Fallback for agents that leave zxAnOpticalModuleType empty: zxAnOpticalIfRate
     * carries the line rate in units of 0.1 Gbps.
     */
    private function lineRate(mixed $value): ?string
    {
        $rate = $this->sane($value);

        return $rate ? rtrim(rtrim(sprintf('%.1f', $rate / 10), '0'), '.') . 'G' : null;
    }

    /**
     * ZXA10 returns 0x7fffffff for a value the module does not support.
     */
    private function sane(mixed $value): ?int
    {
        return (is_numeric($value) && (int) $value !== 2147483647) ? (int) $value : null;
    }

    private function fibreType(mixed $value): ?string
    {
        return match ((int) $value) {
            1 => 'SM',
            2 => 'MM',
            default => null,
        };
    }
}
