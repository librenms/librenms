<?php

/**
 * Orionos.php
 *
 * Orion / NAG OS transceiver discovery using ORION-FIBER-MIB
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

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Orionos extends OS implements TransceiverDiscovery
{
    /**
     * @return Collection<int|string, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()
            ->enumStrings()
            ->walk('ORION-FIBER-MIB::orionFiberTable')
            ->mapTable(function (array $data, $ifIndex): ?Transceiver {
                $portId = (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                $rawType = (string) ($data['ORION-FIBER-MIB::orionFiberTransceiverType'] ?? '');
                $serial = trim((string) ($data['ORION-FIBER-MIB::orionFiberSerialNumber'] ?? ''));

                // Skip entries with no matching port or empty SFP slots
                if ($portId === 0 || ($rawType === '' || $rawType === 'unknown') && $serial === '') {
                    return null;
                }

                $wavelength = (int) ($data['ORION-FIBER-MIB::orionFiberWavelength'] ?? 0);
                [$cable, $distance] = $this->resolveCableAndDistance($data, $rawType);
                $ddmStatus = strtolower((string) ($data['ORION-FIBER-MIB::orionFiberDDMSupportStatus'] ?? ''));

                return new Transceiver([
                    'port_id' => $portId,
                    'index' => $ifIndex,
                    'entity_physical_index' => $ifIndex,
                    'type' => $this->mapTransceiverType($rawType),
                    'serial' => $serial !== '' ? substr($serial, 0, 32) : null,
                    'ddm' => in_array($ddmStatus, ['true', '1'], true),
                    'cable' => $cable,
                    'distance' => $distance,
                    'wavelength' => $wavelength > 0 ? $wavelength : null,
                    'connector' => $this->mapConnectorType((string) ($data['ORION-FIBER-MIB::orionFiberConnectorType'] ?? '')),
                    'channels' => $this->resolveChannels($rawType),
                ]);
            })
            ->filter();
    }

    private function mapTransceiverType(string $rawType): ?string
    {
        return match ($rawType) {
            '', 'unknown' => null,
            'fiber100BASEGTSFP' => '100BASE-T SFP',
            'fiber100BASESXSFP' => '100BASE-SX SFP',
            'fiber100BASELXSFP' => '100BASE-LX SFP',
            'fiber100BASELHSFP' => '100BASE-LH SFP',
            'fiber100BASEZXSFP' => '100BASE-ZX SFP',
            'fiber100CopperSFP' => '100BASE-T Copper SFP',
            'fiber1000BASEGTSFP' => '1000BASE-T SFP',
            'fiber1000BASESXSFP' => '1000BASE-SX SFP',
            'fiber1000BASELXSFP' => '1000BASE-LX SFP',
            'fiber1000BASELHSFP' => '1000BASE-LH SFP',
            'fiber1000BASEZXSFP' => '1000BASE-ZX SFP',
            'fiber1000CopperSFP' => '1000BASE-T Copper SFP',
            'fiber10GCopperSFPPlus' => '10GBASE-T Copper SFP+',
            'fiber10GBASESRSFPPlus' => '10GBASE-SR SFP+',
            'fiber10GBASELRSFPPlus' => '10GBASE-LR SFP+',
            'fiber10GBASEERSFPPlus' => '10GBASE-ER SFP+',
            'fiber10GBASEZRSFPPlus' => '10GBASE-ZR SFP+',
            'fiber10GActiveCableSFPPlus' => '10G Active Cable SFP+',
            'fiber10GCopperXFP' => '10G Copper XFP',
            'fiber10GBASESRXFP' => '10GBASE-SR XFP',
            'fiber10GBASELRXFP' => '10GBASE-LR XFP',
            'fiber10GBASEERXFP' => '10GBASE-ER XFP',
            'fiber10GBASEZRXFP' => '10GBASE-ZR XFP',
            'fiber40GActiveCableQSFPPlus' => '40G Active Cable QSFP+',
            'fiber40GLR4QSFPPlus' => '40GBASE-LR4 QSFP+',
            'fiber40GCopperQSFPPlus' => '40G Copper QSFP+',
            'fiber40GSR4QSFPPlus' => '40GBASE-SR4 QSFP+',
            'fiber2500CopperSFP' => '2500BASE-T Copper SFP',
            'fiberFC16G' => '16G FC',
            'fiberFC8G' => '8G FC',
            'fiberFC4G' => '4G FC',
            'fiberFC2G' => '2G FC',
            // Undocumented enums observed on newer Orion hardware (MIB ends at 33)
            '43' => '25GBASE-SR SFP28',
            '47' => '10G SFP+ DAC',
            default => ctype_digit($rawType) ? "Unknown ($rawType)" : $rawType,
        };
    }

    private function mapConnectorType(string $rawConnector): ?string
    {
        return match ($rawConnector) {
            '', 'meaningless', 'unknownorunspecified', 'vendorspecific' => null,
            'sc' => 'SC',
            'fiberChannelStyle1CopperConnector' => 'FC Style 1',
            'fiberChannelStyle2CopperConnector' => 'FC Style 2',
            'bncortnc' => 'BNC/TNC',
            'fiberChannelCoaxialHeaders' => 'FC Coax',
            'fiberJack' => 'Fiber Jack',
            'lc' => 'LC',
            'mtrj' => 'MT-RJ',
            'mu' => 'MU',
            'sg' => 'SG',
            'opticalPigtail' => 'Optical Pigtail',
            'hssdcII' => 'HSSDC II',
            'copperPigtail' => 'Copper Pigtail',
            'mpo' => 'MPO',
            'rj45' => 'RJ45',
            'noSparableConnector' => 'Non-separable',
            default => $rawConnector,
        };
    }

    /**
     * Resolve cable type (max 16 chars) and distance in meters.
     * Note: orionFiberTransferDistanceSMF is reported in kilometers;
     * all other distance objects in ORION-FIBER-MIB are in meters.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?int}
     */
    private function resolveCableAndDistance(array $data, string $rawType): array
    {
        $smfKm = (int) ($data['ORION-FIBER-MIB::orionFiberTransferDistanceSMF'] ?? 0);
        if ($smfKm > 0) {
            return ['SM', $smfKm * 1000];
        }

        $mmFields = [
            'ORION-FIBER-MIB::orionFiberTransferDistance50umOM3',
            'ORION-FIBER-MIB::orionFiberTransferDistanceEBW50um',
            'ORION-FIBER-MIB::orionFiberTransferDistance50umOM2',
            'ORION-FIBER-MIB::orionFiberTransferDistance50um',
            'ORION-FIBER-MIB::orionFiberTransferDistance62point5umOM1',
            'ORION-FIBER-MIB::orionFiberTransferDistance62point5um',
        ];
        foreach ($mmFields as $field) {
            $meters = (int) ($data[$field] ?? 0);
            if ($meters > 0) {
                return ['MM', $meters];
            }
        }

        $copperMeters = (int) ($data['ORION-FIBER-MIB::orionFiberTransferDistanceCopper'] ?? 0);
        if ($copperMeters > 0) {
            return ['Copper', $copperMeters];
        }

        $assemblyMeters = (int) ($data['ORION-FIBER-MIB::orionFiberTransferDistanceCableAssembly'] ?? 0);
        if ($assemblyMeters > 0) {
            $cable = str_contains($rawType, 'ActiveCable') ? 'AOC' : 'DAC';

            return [$cable, $assemblyMeters];
        }

        return [null, null];
    }

    private function resolveChannels(string $rawType): int
    {
        return str_contains($rawType, 'QSFPPlus') ? 4 : 1;
    }
}
