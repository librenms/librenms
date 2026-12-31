<?php

/**
 * Metaview.php
 *
 * MetaView Server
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

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use SnmpQuery;

class Metaview extends OS
{
    /**
     * Call statistics of the first row of METASWITCH-MIB::cFSStatsR4Table: the current 5 minutes of the first call feature server.
     * The oids are numeric because net-snmp needs most of a minute to load METASWITCH-MIB.
     *
     * @return Collection<int, Sensor>
     */
    #[DiscoversSensors('call-statistics', SensorType::Count)]
    protected function discoverCallStatistics(): Collection
    {
        $sensors = new Collection;
        // the names are the sensor indexes, columns 97 and 102 differ from the MIB to keep the graph history
        $counters = [
            '.1.2.826.0.1.1578918.6.1579.1.19' => ['cFSStatsR4TIClsClsCurCon', 'Traffic Information: Calls', 'Calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.20' => ['cFSStatsR4TIClsCallsCurrConnecting', 'Traffic Information: Calls', 'Calls currently connecting'],
            '.1.2.826.0.1.1578918.6.1579.1.21' => ['cFSStatsR4TIClsCallsCurrDisconnecting', 'Traffic Information: Calls', 'Calls currently disconnecting'],
            '.1.2.826.0.1.1578918.6.1579.1.23' => ['cFSStatsR4TrfcIEmgncyCallsClsCurCon', 'Traffic Information: Emergency Calls', 'Emergency calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.24' => ['cFSStatsR4TrfcIEmgncyCallsCallsCurrConnecting', 'Traffic Information: Emergency Calls', 'Emergency calls currently connecting'],
            '.1.2.826.0.1.1578918.6.1579.1.26' => ['cFSStatsR4CAtsSubscr', 'Traffic Information: Calls originated on-switch', 'Total call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.27' => ['cFSStatsR4CAtsTrnk', 'Traffic Information: Calls from trunks', 'Total call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.29' => ['cFSStatsR4CFlsTotSubscr', 'Traffic Information: Calls originated on-switch', 'Failed call attempt'],
            '.1.2.826.0.1.1578918.6.1579.1.30' => ['cFSStatsR4CFlsTotTrnk', 'Traffic Information: Calls from trunks', 'Failed call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.32' => ['cFSStatsR4CFlsSubBusySubscr', 'Call attempt failures: Called on-switch subscriber busy', 'Calls originated on-switch subscriber busy'],
            '.1.2.826.0.1.1578918.6.1579.1.33' => ['cFSStatsR4CFlsSubBusyTrnk', 'Call attempt failures: Called on-switch subscriber busy', 'Calls from trunks subscribers busy'],
            '.1.2.826.0.1.1578918.6.1579.1.35' => ['cFSStatsR4CFlsSubUnavailSubscr', 'Call attempt failures: Called on-switch subscriber device unavailable', 'Calls originated on-switch subscriber device unavailable'],
            '.1.2.826.0.1.1578918.6.1579.1.36' => ['cFSStatsR4CFlsSubUnavailTrnk', 'Call attempt failures: Called on-switch subscriber device unavailable', 'Calls from trunks subscriber device unavailable'],
            '.1.2.826.0.1.1578918.6.1579.1.41' => ['cFSStatsR4CFlsTrnkNetBOrFSubscr', 'Call attempt failures: Remote called subscriber or remote trunk busy', 'On-switch remote called subscriber or remote trunk busy'],
            '.1.2.826.0.1.1578918.6.1579.1.42' => ['cFSStatsR4CFlsTrnkNetBOrFTrnk', 'Call attempt failures: Remote called subscriber or remote trunk busy', 'Trunks remote called subscriber or remote trunk busy'],
            '.1.2.826.0.1.1578918.6.1579.1.53' => ['cFSStatsR4CFlsRtgFaildSubscr', 'Call attempt failures: Routing failed', 'Calls originated on-switch routing failed'],
            '.1.2.826.0.1.1578918.6.1579.1.54' => ['cFSStatsR4CFlsRtgFaildTrnk', 'Call attempt failures: Routing failed', 'Calls from trunks routing failed'],
            '.1.2.826.0.1.1578918.6.1579.1.62' => ['cFSStatsR4CFlsSigFaildSubscr', 'Call attempt failures: Signaling failed', 'Calls originated on-switch signaling failed'],
            '.1.2.826.0.1.1578918.6.1579.1.63' => ['cFSStatsR4CFlsSigFaildTrnk', 'Call attempt failures: Signaling failed', 'Calls from trunks signaling failed'],
            '.1.2.826.0.1.1578918.6.1579.1.65' => ['cFSStatsR4CFlsSysCgstnSubscr', 'Call attempt failures: System congestion', 'Calls originated on-switch system congestion'],
            '.1.2.826.0.1.1578918.6.1579.1.66' => ['cFSStatsR4CFlsSysCgstnTrnk', 'Call attempt failures: System congestion', 'Calls from trunks system congestion'],
            '.1.2.826.0.1.1578918.6.1579.1.71' => ['cFSStatsR4ActCFlsSubscr', 'Traffic Information: Connected call failures', 'Calls originated on-switch'],
            '.1.2.826.0.1.1578918.6.1579.1.72' => ['cFSStatsR4ActCFlsTrnk', 'Traffic Information: Connected call failures', 'Calls from trunks'],
            '.1.2.826.0.1.1578918.6.1579.1.73' => ['cFSStatsR4CFlsCallServsSubscr', 'Calls attempt failures: Handled by Call Service', 'Calls originated on-switch calls service failures'],
            '.1.2.826.0.1.1578918.6.1579.1.74' => ['cFSStatsR4CFlsCallServsTrnk', 'Calls attempt failures: Handled by Call Service', 'Calls from trunks calls service failures'],
            '.1.2.826.0.1.1578918.6.1579.1.75' => ['cFSStatsR4SubOrigCallsNum', 'Traffic Information: Calls originated on-switch', 'Calls in progress'],
            '.1.2.826.0.1.1578918.6.1579.1.76' => ['cFSStatsR4SubOrigCallsHighWaterMark', 'Traffic Information: Calls originated on-switch', 'Calls in progress (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.77' => ['cFSStatsR4SubOrigCallsLowWaterMark', 'Traffic Information: Calls originated on-switch', 'Calls in progress (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.78' => ['cFSStatsR4TIClsOriginatedOnSwitchCallUsage', 'Traffic Information: Calls originated on-switch', 'Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.79' => ['cFSStatsR4InTrnkCallsNum', 'Traffic Information: Calls from trunks', 'Calls in progress'],
            '.1.2.826.0.1.1578918.6.1579.1.80' => ['cFSStatsR4InTrnkCallsHighWaterMark', 'Traffic Information: Calls from trunks', 'Calls in progress (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.81' => ['cFSStatsR4InTrnkCallsLowWaterMark', 'Traffic Information: Calls from trunks', 'Calls in progress (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.82' => ['cFSStatsR4TrfcITrnksCallUsage', 'Traffic Information: Calls from trunks', 'Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.83' => ['cFSStatsR4CTpOnSwSuccessfulCallAttempts', 'Call topology: On-switch', 'On-switch successful call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.84' => ['cFSStatsR4CTpOnSwClsCCon', 'Call topology: On-switch', 'On-switch Calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.85' => ['cFSStatsR4CTpOnSwClsCConHighWaterMark', 'Call topology: On-switch', 'On-switch Calls currently connected (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.86' => ['cFSStatsR4CTpOnSwClsCConLowWaterMark', 'Call topology: On-switch', 'On-switch Calls currently connected (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.87' => ['cFSStatsR4CTpOnSwCallUsage', 'Call topology: On-switch', 'On-switch Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.88' => ['cFSStatsR4CTpOnSwSubToTrnkSuccessfulCallAttempts', 'Call topology: On-switch Subscriber to Trunk', 'On-switch subscriber to trunk - Successful call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.89' => ['cFSStatsR4CTOnSwSbTrClsCCon', 'Call topology: On-switch Subscriber to Trunk', 'On-switch subscriber to trunk - Calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.90' => ['cFSStatsR4CTOnSwSbTrClsCConHighWaterMark', 'Call topology: On-switch Subscriber to Trunk', 'On-switch subscriber to trunk - Calls currently connected (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.91' => ['cFSStatsR4CTOnSwSbTrClsCConLowWaterMark', 'Call topology: On-switch Subscriber to Trunk', 'On-switch subscriber to trunk - Calls currently connected (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.92' => ['cFSStatsR4CTpOnSwSubToTrnkCallUsage', 'Call topology: On-switch Subscriber to Trunk', 'On-switch subscriber to trunk - Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.93' => ['cFSStatsR4CTpOnSwSubToIVRSuccessfulCallAttempts', 'Call topology: On-switch Subscriber to IVR', 'On-switch subscriber to IVR - Successful call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.94' => ['cFSStatsR4CTpSwSubToIVRCCon', 'Call topology: On-switch Subscriber to IVR', 'On-switch subscriber to IVR - Calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.95' => ['cFSStatsR4CTpSwSubToIVRCConHighWaterMark', 'Call topology: On-switch Subscriber to IVR', 'On-switch subscriber to IVR - Calls currently connected (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.96' => ['cFSStatsR4CTpSwSubToIVRCConLowWaterMark', 'Call topology: On-switch Subscriber to IVR', 'On-switch subscriber to IVR - Calls currently connected (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.97' => ['cFSStatsR4CTpSwSubToIVRCCallUsage', 'Call topology: On-switch Subscriber to IVR', 'On-switch subscriber to IVR - Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.98' => ['cFSStatsR4CTpTrOnSwSbSuccessfulCallAttempts', 'Call topology: Trunk to On-switch Subscriber', 'Trunk to on-switch subscriber - Successful call attempts'],
            '.1.2.826.0.1.1578918.6.1579.1.99' => ['cFSStatsR4CTpTrOnSwSbClsCCon', 'Call topology: Trunk to On-switch Subscriber', 'Trunk to on-switch subscriber - Calls currently connected'],
            '.1.2.826.0.1.1578918.6.1579.1.100' => ['cFSStatsR4CTpTrOnSwSbClsCConHighWaterMark', 'Call topology: Trunk to On-switch Subscriber', 'Trunk to on-switch subscriber - Calls currently connected (high)'],
            '.1.2.826.0.1.1578918.6.1579.1.101' => ['cFSStatsR4CTpTrOnSwSbClsCConLowWaterMark', 'Call topology: Trunk to On-switch Subscriber', 'Trunk to on-switch subscriber - Calls currently connected (low)'],
            '.1.2.826.0.1.1578918.6.1579.1.102' => ['cFSStatsR4CTpTrSubToOnSwSuccessfulCallAttempts', 'Call topology: Trunk to On-switch Subscriber', 'Trunk to on-switch - Call usage'],
            '.1.2.826.0.1.1578918.6.1579.1.118' => ['cFSStatsR4TrfcIConnectedCallFailsCallsReachingMaxDurn', 'Traffic Information: Connected call failures', 'Calls reaching max duration'],
        ];
        $values = SnmpQuery::numeric()->next(array_keys($counters))->throwIfConnectionError()->values();

        foreach ($counters as $column => [$name, $group, $descr]) {
            // the next oid of a column without rows is in another column or outside of the table
            $oid = array_find_key($values, fn (string $value, string $oid): bool => str_starts_with($oid, "$column."));
            if ($oid === null) {
                continue;
            }

            $sensors->push(new Sensor([
                'sensor_class' => 'count',
                'sensor_oid' => $oid,
                'sensor_index' => $name,
                'sensor_type' => 'metaview',
                'sensor_descr' => $descr,
                // null limits are guessed again when the user resets custom limits
                'sensor_limit_low' => null,
                'sensor_limit_low_warn' => null,
                'sensor_limit_warn' => null,
                'sensor_limit' => null,
                'sensor_current' => $values[$oid],
                'group' => $group,
            ]));
        }

        return $sensors;
    }
}
