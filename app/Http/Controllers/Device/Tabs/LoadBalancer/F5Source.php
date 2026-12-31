<?php

declare(strict_types=1);

/**
 * F5Source.php
 *
 * F5 BIG-IP LTM and GTM objects from the loadbalancers table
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers\Device\Tabs\LoadBalancer;

use App\Models\Loadbalancer;
use LibreNMS\Enum\LoadBalancerType;

class F5Source extends TableLoadBalancerSource
{
    private const array SECTION_GRAPHS = [
        'virtual-servers' => [
            'device_bigip_ltm_allvs_currconns' => 'Current Connections',
            'device_bigip_ltm_allvs_conns' => 'Connections',
            'device_bigip_ltm_allvs_bytesin' => 'Bytes In',
            'device_bigip_ltm_allvs_bytesout' => 'Bytes Out',
            'device_bigip_ltm_allvs_pktsin' => 'Packets In',
            'device_bigip_ltm_allvs_pktsout' => 'Packets Out',
        ],
        'bandwidth-controllers' => [
            'device_bigip_ltm_allbwc_BitsDropped' => 'Traffic Dropped',
            'device_bigip_ltm_allbwc_Bitsin' => 'Traffic In',
            'device_bigip_ltm_allbwc_pktsin' => 'Packets In',
        ],
        'wide-ips' => [
            'device_bigip_gtm_allwide_requests' => 'Total Requests',
            'device_bigip_gtm_allwide_resolved' => 'Resolved Requests',
            'device_bigip_gtm_allwide_dropped' => 'Dropped Requests',
        ],
        'gslb-pools' => [
            'device_bigip_gtm_allpool_requests' => 'Resolved Requests',
            'device_bigip_gtm_allpool_dropped' => 'Dropped Requests',
        ],
    ];

    private const array ITEM_GRAPHS = [
        'virtual-servers' => [
            'device_bigip_ltm_vs_currconns' => 'Current Connections',
            'device_bigip_ltm_vs_conns' => 'Connections',
            'device_bigip_ltm_vs_bytes' => 'Bytes',
            'device_bigip_ltm_vs_pkts' => 'Packets',
        ],
        'pools' => [
            'device_bigip_ltm_allpm_currconns' => 'Current Connections',
            'device_bigip_ltm_allpm_conns' => 'Connections',
            'device_bigip_ltm_allpm_bytesin' => 'Bytes In',
            'device_bigip_ltm_allpm_bytesout' => 'Bytes Out',
            'device_bigip_ltm_allpm_pktsin' => 'Packets In',
            'device_bigip_ltm_allpm_pktsout' => 'Packets Out',
        ],
        'bandwidth-controllers' => [
            'device_bigip_ltm_bwc_BitsDropped' => 'Traffic Dropped',
            'device_bigip_ltm_bwc_Bits' => 'Traffic In',
            'device_bigip_ltm_bwc_pkts' => 'Packets In',
        ],
        'wide-ips' => [
            'device_bigip_gtm_wide_requests' => 'Total Requests',
            'device_bigip_gtm_wide_resolved' => 'Resolved Requests',
            'device_bigip_gtm_wide_dropped' => 'Dropped Requests',
        ],
        'gslb-pools' => [
            'device_bigip_gtm_pool_requests' => 'Resolved Requests',
            'device_bigip_gtm_pool_dropped' => 'Dropped Requests',
        ],
    ];

    public function columns(LoadBalancerSection $section): array
    {
        return match ($section) {
            LoadBalancerSection::Pools => [
                'monitor' => __('Monitor'),
                'active_members' => __('Active Members'),
                'minimum_members' => __('Minimum Members'),
            ],
            LoadBalancerSection::Certificates => ['days_left' => __('Days Left')],
            default => [],
        };
    }

    public function sectionGraphs(LoadBalancerSection $section): array
    {
        return self::SECTION_GRAPHS[$section->value] ?? [];
    }

    public function itemGraphs(LoadBalancerSection $section): array
    {
        return self::ITEM_GRAPHS[$section->value] ?? [];
    }

    /**
     * @return LoadBalancerType[]
     */
    protected function types(): array
    {
        return [
            LoadBalancerType::VirtualServer,
            LoadBalancerType::Pool,
            LoadBalancerType::PoolMember,
            LoadBalancerType::BandwidthController,
            LoadBalancerType::WideIp,
            LoadBalancerType::GslbPool,
            LoadBalancerType::Certificate,
        ];
    }

    protected function sectionFields(LoadBalancerSection $section, Loadbalancer $record): array
    {
        $address = $this->formatAddress($record->address, $record->port);

        return match ($section) {
            LoadBalancerSection::VirtualServers => [
                'address' => $address,
                'pool' => $record->pool,
                'poolId' => $this->poolIds()[$record->pool ?? ''] ?? null,
            ],
            LoadBalancerSection::Pools => [
                'columns' => [
                    'monitor' => (string) $record->extra('monitor', ''),
                    'active_members' => (string) $record->extra('active_members', ''),
                    'minimum_members' => (string) $record->extra('minimum_members', ''),
                ],
                'details' => [
                    __('Pool Down Action') => (string) $record->extra('pool_down_action', ''),
                ],
            ],
            LoadBalancerSection::PoolMembers => [
                'address' => $address,
                'pool' => $record->pool,
                'poolId' => $this->poolIds()[$record->pool ?? ''] ?? null,
            ],
            LoadBalancerSection::Certificates => [
                'columns' => ['days_left' => (string) $record->extra('days_left', '')],
            ],
            default => [],
        };
    }
}
