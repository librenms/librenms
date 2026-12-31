<?php

declare(strict_types=1);

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use SnmpQuery;

class Orionos extends OS implements TransceiverDiscovery
{
    /**
     * @return Collection<int, Transceiver>
     */
    public function discoverTransceivers(): Collection
    {
        // missing in ORION-FIBER-MIB, names from RUIJIE-FIBER-MIB which describes the same table
        $newerTypes = [
            34 => 'fiber40GER4QSFPPlus',
            35 => 'fiber40GZR4QSFPPlus',
            36 => 'fiber100GCableQSFP28',
            37 => 'fiber100GLR4QSFP28',
            38 => 'fiber100GSR4QSFP28',
            39 => 'fiber100GER4QSFP28',
            40 => 'fiber100GZR4QSFP28',
            41 => 'fiber100GCR4QSFP28',
            42 => 'fiber100GPSM4QSFP28',
            43 => 'fiber25GSRSFP28',
            44 => 'fiber25GLRSFP28',
            45 => 'fiber25GERSFP28',
            46 => 'fiber25GZRSFP28',
            47 => 'fiber25GCopperSFP28',
            48 => 'fiber25GActiveCableSFP28',
        ];
        $connectors = [
            'sc' => 'SC',
            'lc' => 'LC',
            'mtrj' => 'MT-RJ',
            'mpo' => 'MPO',
            'rj45' => 'RJ45',
            'copperPigtail' => 'Copper Pigtail',
        ];
        // meters, except for single mode
        $distances = [
            'ORION-FIBER-MIB::orionFiberTransferDistanceSMF' => 'SM',
            'ORION-FIBER-MIB::orionFiberTransferDistance50umOM3' => 'MM',
            'ORION-FIBER-MIB::orionFiberTransferDistanceEBW50um' => 'MM', // XFP
            'ORION-FIBER-MIB::orionFiberTransferDistance50umOM2' => 'MM',
            'ORION-FIBER-MIB::orionFiberTransferDistance50um' => 'MM', // XFP
            'ORION-FIBER-MIB::orionFiberTransferDistance62point5umOM1' => 'MM',
            'ORION-FIBER-MIB::orionFiberTransferDistance62point5um' => 'MM', // XFP
            'ORION-FIBER-MIB::orionFiberTransferDistanceCopper' => 'Copper',
            'ORION-FIBER-MIB::orionFiberTransferDistanceCableAssembly' => 'Copper', // QSFP+
        ];

        return SnmpQuery::enumStrings()->walk('ORION-FIBER-MIB::orionFiberTable')->throwIfConnectionError()
            ->mapTable(function (array $data, $ifIndex) use ($newerTypes, $connectors, $distances): ?Transceiver {
                $portId = PortCache::getIdFromIfIndex($ifIndex, $this->getDevice());
                $type = $data['ORION-FIBER-MIB::orionFiberTransceiverType'] ?? 'unknown';
                $serial = $data['ORION-FIBER-MIB::orionFiberSerialNumber'] ?? '';

                if ($portId === null || ($type === 'unknown' && $serial === '')) {
                    return null; // empty slot
                }

                $type = $newerTypes[$type] ?? $type;
                $column = array_find_key($distances, fn (string $cable, string $column): bool => ! empty($data[$column])) ?? '';
                $cable = $distances[$column] ?? null;
                $distance = $data[$column] ?? null;

                return new Transceiver([
                    'port_id' => $portId,
                    'index' => $ifIndex,
                    'entity_physical_index' => $ifIndex,
                    'type' => Str::of($type)->after('fiber')->replace('Plus', '+')->replaceMatches('/Q?SFP|XFP/', ' $0')->toString(),
                    'serial' => $serial,
                    'ddm' => ($data['ORION-FIBER-MIB::orionFiberDDMSupportStatus'] ?? null) === 'true',
                    'cable' => $cable,
                    'distance' => $cable === 'SM' ? $distance * 1000 : $distance,
                    'wavelength' => ($data['ORION-FIBER-MIB::orionFiberWavelength'] ?? 0) ?: null,
                    'connector' => $connectors[$data['ORION-FIBER-MIB::orionFiberConnectorType'] ?? ''] ?? null,
                    'channels' => str_contains($type, 'QSFP') ? 4 : 1,
                ]);
            })->filter()->values();
    }
}
