<?php

/**
 * Bdcom.php
 *
 * BDCOM OS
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
 * @copyright  2025 Frederik Kriewitz
 * @author     Frederik Kriewitz <frederik@kriewitz.eu>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Sensor;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\OS\Traits\NmsLldpMib;
use LibreNMS\Util\Mac;
use LibreNMS\Util\StringHelpers;
use SnmpQuery;

class Bdcom extends OS implements TransceiverDiscovery
{
    use NmsLldpMib;

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()->walk('NMS-IF-MIB::ifSfpParameterTable')->mapTable(function ($data, $index): ?Transceiver {
            $ifIndex = $data['NMS-IF-MIB::ifSfpIndex'];
            if ($data['NMS-IF-MIB::sfpPresentStatus'] != 1) {
                return null;
            }

            $types = [
                1 => 'SFP',
                2 => 'DAC',
                3 => null,
            ];

            $type = $types[$data['NMS-IF-MIB::type']] ?? 'unknown type ' . $data['NMS-IF-MIB::type'];

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => $ifIndex,
                'entity_physical_index' => $ifIndex,
                'type' => $type,
                'vendor' => $data['NMS-IF-MIB::vendname'] ?? null,
                'model' => $data['NMS-IF-MIB::vendorPN'] ?? null,
                'serial' => $data['NMS-IF-MIB::sfpSeqNum'] ?? null,
                'distance' => $data['NMS-IF-MIB::transDist'] ?? null,
                'wavelength' => $data['NMS-IF-MIB::waveLen'] ?? null,
            ]);
        })->filter();
    }

    /**
     * The ONU names are indexed by port and MAC, the RX power by the ifIndex of the ONU.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('epon-onu', SensorType::Dbm)]
    protected function discoverEponOnuSensors(): Collection
    {
        $rxPower = collect(SnmpQuery::walk('NMS-EPON-ONU::opModuleRxPower')->throwIfConnectionError()->pluck('NMS-EPON-ONU::opModuleRxPower'))
            ->reject(fn ($value): bool => in_array($value, ['0', '65535', '-65535'])); // no reading

        if ($rxPower->isEmpty()) {
            return new Collection;
        }

        $macs = SnmpQuery::walk('NMS-EPON-ONU::onuID')->pluck('NMS-EPON-ONU::onuID');
        $names = collect(SnmpQuery::numericIndex()->walk('NMS-EPON-LLID-ONU-BIND::llidOnuBindDesc')->pluck('NMS-EPON-LLID-ONU-BIND::llidOnuBindDesc'))
            ->map(function (string $name): string {
                $text = StringHelpers::decodeSnmpHexText($name);

                // names such as "12" or "AB 12" look like hex too, but do not decode to text
                return preg_match('/^\P{C}{2,}$/u', $text) ? $text : $name;
            })
            ->reject(fn ($name): bool => in_array($name, ['', 'N/A']))
            ->mapWithKeys(fn ($name, $index): array => [Str::after($index, '.') => $name]);

        return $rxPower->map(function ($value, $ifIndex) use ($macs, $names): Sensor {
            $port = PortCache::getNameFromIfIndex($ifIndex, $this->getDevice()) ?? "ifIndex $ifIndex";
            $name = $names->get(Mac::parseSnmp($macs[$ifIndex] ?? '')->oid());

            return new Sensor([
                'sensor_class' => SensorType::Dbm->value,
                'sensor_oid' => ".1.3.6.1.4.1.3320.101.10.5.1.5.$ifIndex",
                'sensor_index' => "opModuleRxPower.$ifIndex",
                'sensor_type' => 'bdcom',
                'sensor_descr' => $name === null ? "$port ONU RX" : "$port ONU RX - $name",
                'group' => 'ONU Optical',
                'sensor_divisor' => 10,
                'sensor_current' => $value / 10,
                'entPhysicalIndex' => $ifIndex,
                'entPhysicalIndex_measured' => 'ports',
            ]);
        })->values();
    }
}
