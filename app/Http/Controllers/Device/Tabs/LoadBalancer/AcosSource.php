<?php

declare(strict_types=1);

/**
 * AcosSource.php
 *
 * Reads A10 ACOS SLB objects from the loadbalancers table as load balancer sections.
 * ACOS calls pools "Service Groups".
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

namespace App\Http\Controllers\Device\Tabs\LoadBalancer;

use App\Models\Loadbalancer;
use LibreNMS\Enum\LoadBalancerType;

class AcosSource extends TableLoadBalancerSource
{
    /** @var array<string, string>|null real server addresses by name */
    private ?array $serverAddresses = null;

    public function columns(LoadBalancerSection $section): array
    {
        return match ($section) {
            LoadBalancerSection::PoolMembers => ['priority' => __('Priority')],
            LoadBalancerSection::RealServers => ['health_monitor' => __('Health Monitor')],
            default => [],
        };
    }

    /**
     * @return LoadBalancerType[]
     */
    protected function types(): array
    {
        return [
            LoadBalancerType::VirtualServer,
            LoadBalancerType::VirtualService,
            LoadBalancerType::Pool,
            LoadBalancerType::PoolMember,
            LoadBalancerType::RealServer,
        ];
    }

    protected function sectionFields(LoadBalancerSection $section, Loadbalancer $record): array
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => [
                'address' => $record->address,
            ],
            LoadBalancerSection::VirtualServices => [
                'address' => $this->formatAddress($record->address, $record->port),
                'pool' => $record->pool,
                'poolId' => $this->poolIds()[$record->pool ?? ''] ?? null,
                'details' => [__('Virtual Server') => (string) $record->extra('vs_name', '')],
            ],
            LoadBalancerSection::PoolMembers => [
                'address' => $this->formatAddress($this->serverAddresses()[$record->name] ?? null, $record->port),
                'pool' => $record->pool,
                'poolId' => $this->poolIds()[$record->pool ?? ''] ?? null,
                'columns' => ['priority' => (string) $record->extra('priority', '')],
            ],
            LoadBalancerSection::RealServers => [
                'address' => $record->address,
                'columns' => ['health_monitor' => (string) $record->extra('health_monitor', '')],
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string>
     */
    private function serverAddresses(): array
    {
        return $this->serverAddresses ??= $this->records(LoadBalancerType::RealServer)
            ->mapWithKeys(fn (Loadbalancer $record): array => [$record->name => (string) ($record->address ?? '')])
            ->filter()
            ->all();
    }
}
