<?php

/**
 * Exa.php
 *
 * Calix EXA OS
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
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\Device;
use App\Models\Sensor;
use App\Models\StateTranslation;
use App\Models\Transceiver;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\TransceiverDiscovery;
use LibreNMS\OS;
use LibreNMS\Util\UserFuncHelper;
use SnmpQuery;

class Exa extends OS implements OSDiscovery, TransceiverDiscovery
{
    public function discoverOS(Device $device): void
    {
        $response = SnmpQuery::next([
            'E7-Calix-MIB::e7CardSoftwareVersion',
            'E7-Calix-MIB::e7CardSerialNumber',
        ]);

        $device->version = $response->value('E7-Calix-MIB::e7CardSoftwareVersion') ?: null;
        $device->serial = $response->value('E7-Calix-MIB::e7CardSerialNumber') ?: null;
        $device->hardware = 'Calix ' . $device->sysDescr;

        $cards = SnmpQuery::enumStrings()->walk('E7-Calix-MIB::e7CardProvType')->values();
        $card_count = [];
        foreach ($cards as $card) {
            $card_count[$card] = ($card_count[$card] ?? 0) + 1;
        }
        $device->features = implode(', ', array_map(fn (int|string $card): string => ($card_count[$card] > 1 ? $card_count[$card] . 'x ' : '') . $card, array_keys($card_count)));
    }

    public function discoverTransceivers(): Collection
    {
        return SnmpQuery::cache()->walk('E7-Calix-MIB::e7OltPonPortTable')->mapTable(function ($data, $shelf, $card, $port): ?Transceiver {
            if ($data['E7-Calix-MIB::e7OltPonPortStatus'] == 0) {
                return null;
            }

            $ifIndex = self::getIfIndex($shelf, $card, $port, 'gpon');

            return new Transceiver([
                'port_id' => (int) PortCache::getIdFromIfIndex($ifIndex, $this->getDevice()),
                'index' => "$shelf.$card.$port",
                'entity_physical_index' => $ifIndex,
            ]);
        })->filter();
    }

    /**
     * In PHP because the ifIndex is calculated and ports without a link have a status but no readings.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('pon-ports', SensorType::Current, SensorType::Dbm, SensorType::State, SensorType::Temperature, SensorType::Voltage)]
    protected function discoverPonPortSensors(): Collection
    {
        return SnmpQuery::cache()->walk('E7-Calix-MIB::e7OltPonPortTable')->throwIfConnectionError()->mapTable(function (array $data, $shelf, $card, $port): array {
            $status = $data['E7-Calix-MIB::e7OltPonPortStatus'] ?? 0;
            if ($status == 0) {
                return [];
            }

            $index = "$shelf.$card.$port";
            $name = "$shelf/$card/$port";
            $voltage = $data['E7-Calix-MIB::e7OltPonPortVoltage'] ?? null;
            $ifIndex = self::getIfIndex($shelf, $card, $port, 'gpon');

            return [
                new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.4.$index",
                    'sensor_index' => "ponStatus.$index",
                    'sensor_type' => 'E7-Calix-MIB::e7OltPonPortStatus',
                    'sensor_descr' => "$name Status",
                    'sensor_current' => $status,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => $name,
                ])->withStates([
                    StateTranslation::define('invalid', 0, Severity::Unknown),
                    StateTranslation::define('linkUp', 1, Severity::Ok),
                    StateTranslation::define('linkDown', 2, Severity::Error),
                ]),
                new Sensor([
                    'sensor_class' => 'temperature',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.5.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'transceiver',
                    'sensor_descr' => "$name xcvr temperature",
                    'sensor_limit_low' => -40,
                    'sensor_limit_low_warn' => -25,
                    'sensor_limit_warn' => 70,
                    'sensor_limit' => 85,
                    'sensor_current' => $data['E7-Calix-MIB::e7OltPonPortTemperature'] ?? null,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => $name,
                ]),
                new Sensor([
                    'sensor_class' => 'current',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.6.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'exa',
                    'sensor_descr' => "$name xcvr bias",
                    'sensor_divisor' => 1000000,
                    'sensor_limit_low' => null,
                    'sensor_limit_low_warn' => null,
                    'sensor_limit_warn' => 0.08,
                    'sensor_limit' => 0.1,
                    'sensor_current' => ($data['E7-Calix-MIB::e7OltPonPortTxBias'] ?? 0) / 1000000,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]),
                new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.7.$index",
                    'sensor_index' => "tx.$index",
                    'sensor_type' => 'exa',
                    'sensor_descr' => "$name xcvr TX power",
                    'sensor_divisor' => 10000,
                    'sensor_limit_low' => 0,
                    'sensor_limit_low_warn' => 0.2,
                    'sensor_limit_warn' => 5.8,
                    'sensor_limit' => 6,
                    'sensor_current' => UserFuncHelper::apply('mw_to_dbm', ($data['E7-Calix-MIB::e7OltPonPortTxPower'] ?? 0) / 10000),
                    'user_func' => 'mw_to_dbm',
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]),
                new Sensor([
                    'sensor_class' => 'dbm',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.8.$index",
                    'sensor_index' => "rx.$index",
                    'sensor_type' => 'exa',
                    'sensor_descr' => "$name xcvr RX power",
                    'sensor_divisor' => 10000,
                    'sensor_limit_low' => -28,
                    'sensor_limit_low_warn' => -27,
                    'sensor_limit_warn' => -8,
                    'sensor_limit' => -7,
                    'sensor_current' => UserFuncHelper::apply('mw_to_dbm', ($data['E7-Calix-MIB::e7OltPonPortRxPower'] ?? 0) / 10000),
                    'user_func' => 'mw_to_dbm',
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]),
                new Sensor([
                    'sensor_class' => 'voltage',
                    'sensor_oid' => ".1.3.6.1.4.1.6321.1.2.2.2.1.6.2.1.9.$index",
                    'sensor_index' => $index,
                    'sensor_type' => 'exa',
                    'sensor_descr' => "$name xcvr voltage",
                    'sensor_divisor' => 1000,
                    'sensor_limit_low' => 3,
                    'sensor_limit_low_warn' => 3.1,
                    'sensor_limit_warn' => 3.5,
                    'sensor_limit' => 3.6,
                    'sensor_current' => is_numeric($voltage) ? $voltage / 1000 : null,
                    'entPhysicalIndex' => $ifIndex,
                    'entPhysicalIndex_measured' => 'ports',
                    'group' => 'transceiver',
                ]),
            ];
        })->flatten();
    }

    public static function getIfIndex(int $chassis, int $slot, int $id, string $type): int
    {
        // doesn't work for stacked chassis, I don't have enough info to figure out how it works
        $offset = match ($type) {
            'gpon' => 20000,
            default => 0,
        };

        return $offset + (10000 * $chassis) + ($slot * 100) + $id;
    }
}
