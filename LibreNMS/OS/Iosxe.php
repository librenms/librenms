<?php

/**
 * Iosxe.php
 *
 * Cisco IOS-XE Wireless LAN Controller
 * Cisco IOS-XE ISIS Neighbors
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
 * @copyright  2017 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\OS;

use App\Facades\PortCache;
use App\Models\IsisAdjacency;
use App\Models\Sensor;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Discovery\IsIsDiscovery;
use LibreNMS\Interfaces\Discovery\PoeDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessCellDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessChannelDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrpDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRsrqDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessRssiDiscovery;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessSnrDiscovery;
use LibreNMS\Interfaces\Polling\IsIsPolling;
use LibreNMS\Interfaces\Polling\OSPolling;
use LibreNMS\Interfaces\Polling\PoePolling;
use LibreNMS\Interfaces\Polling\PortSecurityPolling;
use LibreNMS\OS\Traits\CiscoCellular;
use LibreNMS\OS\Traits\CiscoPortSecurity;
use LibreNMS\OS\Traits\CiscoPowerEthernet;
use LibreNMS\Util\IP;
use SnmpQuery;

class Iosxe extends Ciscowlc implements
    IsIsDiscovery,
    IsIsPolling,
    OSPolling,
    WirelessCellDiscovery,
    WirelessChannelDiscovery,
    WirelessRssiDiscovery,
    WirelessRsrqDiscovery,
    WirelessRsrpDiscovery,
    WirelessSnrDiscovery,
    PortSecurityPolling,
    PoeDiscovery,
    PoePolling
{
    use Traits\CiscoIosPorts;
    use SyncsModels;
    use CiscoCellular;
    use CiscoPortSecurity;
    use CiscoPowerEthernet;

    /**
     * Array of shortened ISIS codes
     *
     * @var array
     */
    protected $isis_codes = [
        'l1IntermediateSystem' => 'L1',
        'l2IntermediateSystem' => 'L2',
        'l1L2IntermediateSystem' => 'L1L2',
    ];

    public function discoverIsIs(): Collection
    {
        // Check if the device has any ISIS enabled interfaces
        $circuits = SnmpQuery::enumStrings()->walk('CISCO-IETF-ISIS-MIB::ciiCirc');
        $adjacencies = new Collection;

        if ($circuits->isValid()) {
            $circuits = $circuits->table(1);
            $adjacencies_data = SnmpQuery::enumStrings()->walk('CISCO-IETF-ISIS-MIB::ciiISAdj')->table(2);

            foreach ($adjacencies_data as $circuit_index => $adjacency_list) {
                foreach ($adjacency_list as $adjacency_index => $adjacency_data) {
                    if (empty($circuits[$circuit_index]['CISCO-IETF-ISIS-MIB::ciiCircIfIndex'])) {
                        continue;
                    }

                    if (($circuits[$circuit_index]['CISCO-IETF-ISIS-MIB::ciiCircPassiveCircuit'] ?? 'true') == 'true') {
                        continue; // Do not poll passive interfaces and bad data
                    }

                    $adjacencies->push(new IsisAdjacency([
                        'device_id' => $this->getDeviceId(),
                        'index' => "[$circuit_index][$adjacency_index]",
                        'ifIndex' => $circuits[$circuit_index]['CISCO-IETF-ISIS-MIB::ciiCircIfIndex'],
                        'port_id' => PortCache::getIdFromIfIndex($circuits[$circuit_index]['CISCO-IETF-ISIS-MIB::ciiCircIfIndex'], $this->getDevice()),
                        'isisCircAdminState' => $circuits[$circuit_index]['CISCO-IETF-ISIS-MIB::ciiCircAdminState'] ?? 'down',
                        'isisISAdjState' => $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjState'] ?? 'down',
                        'isisISAdjNeighSysType' => Arr::get($this->isis_codes, $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjNeighSysType'] ?? '', 'unknown'),
                        'isisISAdjNeighSysID' => $this->formatIsIsId($adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjNeighSysID'] ?? ''),
                        'isisISAdjNeighPriority' => $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjNeighPriority'] ?? '',
                        'isisISAdjLastUpTime' => $this->parseAdjacencyTime($adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjLastUpTime'] ?? 0),
                        'isisISAdjAreaAddress' => implode(',', array_map($this->formatIsIsId(...), $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjAreaAddress'] ?? [])),
                        'isisISAdjIPAddrType' => implode(',', $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjIPAddrType'] ?? []),
                        'isisISAdjIPAddrAddress' => implode(',', array_map(fn ($ip): string => (string) IP::fromHexString($ip, true), $adjacency_data['CISCO-IETF-ISIS-MIB::ciiISAdjIPAddrAddress'] ?? [])),
                    ]));
                }
            }
        }

        return $adjacencies;
    }

    public function pollIsIs($adjacencies): Collection
    {
        $states = SnmpQuery::enumStrings()->walk('CISCO-IETF-ISIS-MIB::ciiISAdjState')->values();
        $up_count = array_count_values($states)['up'] ?? 0;

        if ($up_count !== $adjacencies->count()) {
            Log::info('New Adjacencies, running discovery');

            return $this->fillNew($adjacencies, $this->discoverIsIs());
        }

        $uptime = SnmpQuery::walk('CISCO-IETF-ISIS-MIB::ciiISAdjLastUpTime')->values();

        return $adjacencies->each(function ($adjacency) use ($states, $uptime): void {
            $adjacency->isisISAdjState = $states['CISCO-IETF-ISIS-MIB::ciiISAdjState' . $adjacency->index] ?? $adjacency->isisISAdjState;
            $adjacency->isisISAdjLastUpTime = $this->parseAdjacencyTime($uptime['CISCO-IETF-ISIS-MIB::ciiISAdjLastUpTime' . $adjacency->index] ?? 0);
        });
    }

    /**
     * Converts SNMP time to int in seconds
     *
     * @param  string|int  $uptime
     */
    protected function parseAdjacencyTime($uptime): int
    {
        return (int) round(max($uptime, 1) / 100);
    }

    protected function formatIsIsId(string $raw): string
    {
        return str_replace(' ', '.', trim($raw));
    }

    /**
     * Stratix IOS-XE agents reject GETNEXT/GETBULK on CISCO-DLR-MIB, so probe ring IDs 1..32 with GET.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('cisco-dlr', SensorType::State)]
    protected function discoverCiscoDlrStateSensors(): Collection
    {
        $networkStatusOids = array_map(
            fn (int $ring): string => "CISCO-DLR-MIB::ciscoDlrRingNetworkStatus.$ring",
            range(1, 32),
        );

        $activeRings = [];
        foreach (SnmpQuery::get($networkStatusOids)->throwIfConnectionError()->pluck() as $ring => $status) {
            if (is_numeric($status)) {
                $activeRings[(int) $ring] = (int) $status;
            }
        }

        if ($activeRings === []) {
            return new Collection;
        }

        $columns = [
            'ciscoDlrRingNetworkStatus' => [
                'oid' => 'CISCO-DLR-MIB::ciscoDlrRingNetworkStatus',
                'num_oid' => '.1.3.6.1.4.1.9.9.865.1.1.1.4.',
                'descr' => 'Network Status',
                'states' => [
                    ['value' => 0, 'generic' => 2, 'descr' => 'undefined'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'ringNormal'],
                    ['value' => 2, 'generic' => 2, 'descr' => 'ringFault'],
                    ['value' => 3, 'generic' => 2, 'descr' => 'ringUnexcpectedLoop'],
                    ['value' => 4, 'generic' => 2, 'descr' => 'ringPartialFault'],
                    ['value' => 5, 'generic' => 1, 'descr' => 'ringRapidFaultRestore'],
                ],
            ],
            'ciscoDlrRingDeviceState' => [
                'oid' => 'CISCO-DLR-MIB::ciscoDlrRingDeviceState',
                'num_oid' => '.1.3.6.1.4.1.9.9.865.1.1.1.5.',
                'descr' => 'Device State',
                'states' => [
                    ['value' => 0, 'generic' => 2, 'descr' => 'undefined'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'supBackup'],
                    ['value' => 2, 'generic' => 0, 'descr' => 'supActive'],
                    ['value' => 3, 'generic' => 0, 'descr' => 'normalRing'],
                    ['value' => 4, 'generic' => 1, 'descr' => 'nonDlr'],
                ],
            ],
            'ciscoDlrRingGatewayDeviceStatus' => [
                'oid' => 'CISCO-DLR-MIB::ciscoDlrRingGatewayDeviceStatus',
                'num_oid' => '.1.3.6.1.4.1.9.9.865.1.1.1.6.',
                'descr' => 'Gateway Status',
                'states' => [
                    ['value' => 0, 'generic' => 2, 'descr' => 'undefined'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'nonGateway'],
                    ['value' => 2, 'generic' => 0, 'descr' => 'activeGateway'],
                    ['value' => 3, 'generic' => 0, 'descr' => 'backupGateway'],
                    ['value' => 4, 'generic' => 2, 'descr' => 'faultGateway'],
                    ['value' => 5, 'generic' => 0, 'descr' => 'nonSupportedGateway'],
                    ['value' => 6, 'generic' => 1, 'descr' => 'partialFaultGateway'],
                ],
            ],
            'ciscoDlrRingGatewayDeviceState' => [
                'oid' => 'CISCO-DLR-MIB::ciscoDlrRingGatewayDeviceState',
                'num_oid' => '.1.3.6.1.4.1.9.9.865.1.1.1.7.',
                'descr' => 'Gateway State',
                'states' => [
                    ['value' => 0, 'generic' => 3, 'descr' => 'undefined'],
                    ['value' => 1, 'generic' => 0, 'descr' => 'gatewayIdle'],
                    ['value' => 2, 'generic' => 0, 'descr' => 'activeListen'],
                    ['value' => 3, 'generic' => 0, 'descr' => 'activeNormal'],
                    ['value' => 4, 'generic' => 2, 'descr' => 'fault'],
                    ['value' => 5, 'generic' => 0, 'descr' => 'backupNormal'],
                    ['value' => 6, 'generic' => 2, 'descr' => 'lossUplink'],
                    ['value' => 7, 'generic' => 1, 'descr' => 'partialNetworkfault'],
                ],
            ],
        ];

        $otherOids = [];
        foreach (array_keys($activeRings) as $ring) {
            foreach ($columns as $stateName => $column) {
                if ($stateName !== 'ciscoDlrRingNetworkStatus') {
                    $otherOids[] = "{$column['oid']}.$ring";
                }
            }
        }
        $otherValues = SnmpQuery::get($otherOids)->throwIfConnectionError()->valuesByIndex();

        $sensors = new Collection;
        foreach ($activeRings as $ring => $networkStatus) {
            foreach ($columns as $stateName => $column) {
                $value = $stateName === 'ciscoDlrRingNetworkStatus'
                    ? $networkStatus
                    : ($otherValues[$ring][$column['oid']] ?? null);

                if (! is_numeric($value)) {
                    continue;
                }

                $sensors->push(new Sensor([
                    'sensor_class' => 'state',
                    'sensor_oid' => $column['num_oid'] . $ring,
                    'sensor_index' => (string) $ring,
                    'sensor_type' => $stateName,
                    'sensor_descr' => "DLR Ring $ring - {$column['descr']}",
                    'sensor_current' => (int) $value,
                    'group' => 'DLR',
                ])->withStates($column['states']));
            }
        }

        return $sensors;
    }
}
