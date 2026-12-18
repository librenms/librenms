<?php

/*
 * InfineraGroove.php
 *
 * -Description-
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
 * @package    LibreNMS
 * @link       https://www.librenms.org
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Models\Device;
use LibreNMS\Ports\IfMibParser;
use SnmpQuery;

class InfineraGroove extends \LibreNMS\OS
{
    /**
     * Client port tables in CORIANT-GROOVE-MIB, named <type>Entry and <type>Statistics
     */
    private const array CLIENT_PORT_TYPES = ['eth400g', 'eth100g', 'eth40g', 'eth10g', 'fc16g', 'fc8g'];

    /**
     * Groove has no IF-MIB: its client ports are only in the per-speed tables
     * (eth400gTable, eth100gTable ...). Build port data from them, keyed by a
     * numeric ifIndex made from the table index, for ports discovery and polling.
     *
     * @param  bool  $withStatistics  also walk the statistics tables and fill in the counters
     * @return array<int, array<string, mixed>>
     */
    public function getClientPorts(bool $withStatistics): array
    {
        $ports = [];

        foreach (self::CLIENT_PORT_TYPES as $type) {
            preg_match('/[a-z]+(\d+)g/i', $type, $matches);
            $speed = (int) $matches[1];

            $data = SnmpQuery::hideMib()->enumStrings()->walk("CORIANT-GROOVE-MIB::{$type}Entry")->valuesByIndex();
            if ($withStatistics) {
                SnmpQuery::hideMib()->enumStrings()->walk("CORIANT-GROOVE-MIB::{$type}Statistics")->valuesByIndex($data);
            }

            foreach ($data as $index => $entry) {
                if (! isset($entry[$type . 'AdminStatus'])) {
                    continue;
                }

                $ids = explode('.', (string) $index);

                // The CLI port name is not available in SNMP.
                // 400g, 100g and 40g ports use shelfId/slotId/portId,
                // 10g, fc16g and fc8g ports append the subportId with '.'
                $name = (str_contains($type, 'eth') ? $speed . 'gbe' : $type)
                    . '-' . $ids[0] . '/' . $ids[1] . '/' . $ids[3];
                if ($speed < 40) {
                    $name .= '.' . ($ids[4] ?? 0);
                }

                // ifIndex must fit bigint(20): 3 digits for each of the 5 index parts
                $ifIndex = '';
                for ($i = 0; $i <= 4; $i++) {
                    $ifIndex .= sprintf('%03d', $ids[$i] ?? 0);
                }

                $port = [
                    'ifName' => $name,
                    'ifDescr' => $name,
                    'ifAlias' => $entry[$type . 'AliasName'] ?? null,
                    'ifAdminStatus' => $entry[$type . 'AdminStatus'] ?? null,
                    'ifOperStatus' => $entry[$type . 'OperStatus'] ?? null,
                    'ifType' => 'Ethernet',
                    'ifHighSpeed' => $speed * 1000,
                ];

                if ($withStatistics) {
                    $port += [
                        'ifHCInBroadcastPkts' => $entry[$type . 'StatisticsEntryInBroadcastPackets'] ?? null,
                        'ifHCInMulticastPkts' => $entry[$type . 'StatisticsEntryInMulticastPackets'] ?? null,
                        'ifHCInOctets' => $entry[$type . 'StatisticsEntryInOctets'] ?? null,
                        'ifHCInUcastPkts' => $entry[$type . 'StatisticsEntryInPackets'] ?? null,
                        'ifHCOutBroadcastPkts' => $entry[$type . 'StatisticsEntryOutBroadcastPackets'] ?? null,
                        'ifHCOutMulticastPkts' => $entry[$type . 'StatisticsEntryOutMulticastPackets'] ?? null,
                        'ifHCOutOctets' => $entry[$type . 'StatisticsEntryOutOctets'] ?? null,
                        'ifHCOutUcastPkts' => $entry[$type . 'StatisticsEntryOutPackets'] ?? null,
                    ];
                }

                $ports[(int) $ifIndex] = $port;
            }
        }

        return $ports;
    }

    public function discoverOS(Device $device): void
    {
        $oid_list = [
            'neType.0',
            'softwareloadSwloadState.1',
            'softwareloadSwloadState.2',
            'softwareloadSwloadVersion.1',
            'softwareloadSwloadVersion.2',
            'inventoryManufacturerNumber.shelf.1.0.0.0',
        ];

        $data = snmp_get_multi($this->getDeviceArray(), $oid_list, '-OUQs', 'CORIANT-GROOVE-MIB');

        foreach ($data as $value) {
            if (isset($value['softwareloadSwloadState']) && $value['softwareloadSwloadState'] == 'active') {
                $device->version = $value['softwareloadSwloadVersion'];
                break;
            }
        }
        $device->hardware = $data[0]['neType'] ?? null;
        $device->serial = $data['shelf.1.0.0.0']['inventoryManufacturerNumber'] ?? null;
    }

    /**
     * @author     Nick Hilliard <nick@foobar.org>
     * @copyright  2019 Nick Hilliard
     */
    protected function modifyPortData(array $rows): array
    {
        foreach (['eth400g' => 400, 'eth100g' => 100, 'eth40g' => 40, 'eth10g' => 10, 'fc16g' => 16, 'fc8g' => 8] as $type => $speed) {
            $columns = ['ifAlias' => 'AliasName', 'ifAdminStatus' => 'AdminStatus', 'ifOperStatus' => 'OperStatus'];
            foreach (['In', 'Out'] as $direction) {
                foreach (['Octets' => 'Octets', 'UcastPkts' => 'Packets', 'MulticastPkts' => 'MulticastPackets', 'BroadcastPkts' => 'BroadcastPackets'] as $field => $suffix) {
                    $columns['ifHC' . $direction . $field] = 'StatisticsEntry' . $direction . $suffix;
                }
            }
            $map = array_map(fn (string $column): string => "CORIANT-GROOVE-MIB::$type$column", $columns);
            SnmpQuery::enumStrings()
                ->walk(["CORIANT-GROOVE-MIB::{$type}Entry", "CORIANT-GROOVE-MIB::{$type}Statistics"])->throwIfFailed()
                ->mapTable(function (array $values, string ...$indexes) use ($type, $speed, $map, &$rows): void {
                    if (count($indexes) !== 5 || ! isset($values[$map['ifAdminStatus']])) {
                        return;
                    }
                    $name = (str_starts_with($type, 'eth') ? $speed . 'gbe' : $type) . "-$indexes[0]/$indexes[1]/$indexes[3]";
                    $name .= $speed < 40 ? '.' . $indexes[4] : '';
                    $rows[(int) vsprintf('%03d%03d%03d%03d%03d', $indexes)] = ['ifName' => $name, 'ifDescr' => $name, 'ifHighSpeed' => $speed * 1000, 'ifType' => 'Ethernet']
                        + IfMibParser::map($values, $map);
                });
        }

        return $rows;
    }
}
