<?php

declare(strict_types=1);

/**
 * CiscoAceSource.php
 *
 * Cisco ACE load balancer objects from the loadbalancers table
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

class CiscoAceSource extends TableLoadBalancerSource
{
    private const array CONNECTION_SECTION_GRAPHS = [
        'device_loadbalancer_currconns' => 'Current Connections',
        'device_loadbalancer_conns' => 'Connections',
    ];

    private const array CONNECTION_ITEM_GRAPHS = [
        'loadbalancer_currconns' => 'Current Connections',
        'loadbalancer_conns' => 'Connections',
    ];

    public function columns(LoadBalancerSection $section): array
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => ['policy_map' => __('Policy Map')],
            LoadBalancerSection::Pools => ['predictor' => __('Predictor')],
            LoadBalancerSection::PoolMembers,
            LoadBalancerSection::RealServers => ['weight' => __('Weight')],
            default => [],
        };
    }

    public function sectionGraphs(LoadBalancerSection $section): array
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => parent::sectionGraphs($section),
            LoadBalancerSection::RealServers => self::CONNECTION_SECTION_GRAPHS,
            default => [],
        };
    }

    public function itemGraphs(LoadBalancerSection $section): array
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => parent::itemGraphs($section),
            LoadBalancerSection::Pools,
            LoadBalancerSection::PoolMembers,
            LoadBalancerSection::RealServers => self::CONNECTION_ITEM_GRAPHS,
            default => [],
        };
    }

    /**
     * @return list<LoadBalancerType>
     */
    protected function types(): array
    {
        return [
            LoadBalancerType::VirtualServer,
            LoadBalancerType::Pool,
            LoadBalancerType::PoolMember,
            LoadBalancerType::RealServer,
        ];
    }

    protected function sectionFields(LoadBalancerSection $section, Loadbalancer $record): array
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => [
                'address' => $this->formatAddress($record->address, $record->port),
                'columns' => $this->optionalFields(['policy_map' => $record->extra('policy_map')]),
            ],
            LoadBalancerSection::Pools => [
                'columns' => $this->optionalFields(['predictor' => $record->extra('predictor')]),
                'details' => $this->optionalFields([__('Description') => $record->extra('description')]),
            ],
            LoadBalancerSection::PoolMembers => [
                'address' => $this->formatAddress($record->address, $record->port),
                'pool' => $record->pool,
                'poolId' => $this->poolIds()[$record->pool ?? ''] ?? null,
                'columns' => $this->optionalFields(['weight' => $record->extra('weight')]),
                'details' => $this->optionalFields([__('Description') => $record->extra('description')]),
            ],
            LoadBalancerSection::RealServers => [
                'address' => $record->address,
                'columns' => $this->optionalFields(['weight' => $record->extra('weight')]),
                'details' => $this->optionalFields([__('Description') => $record->extra('description')]),
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private function optionalFields(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            if ($value !== null && $value !== '') {
                $fields[$key] = (string) $value;
            }
        }

        return $fields;
    }
}
