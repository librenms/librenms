<?php

declare(strict_types=1);

/**
 * NetscalerSource.php
 *
 * Citrix NetScaler virtual servers from the loadbalancers table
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

class NetscalerSource extends TableLoadBalancerSource
{
    public function columns(LoadBalancerSection $section): array
    {
        return $section === LoadBalancerSection::VirtualServers
            ? ['type' => __('Type')]
            : [];
    }

    /**
     * @return list<LoadBalancerType>
     */
    protected function types(): array
    {
        return [
            LoadBalancerType::VirtualServer,
        ];
    }

    protected function sectionFields(LoadBalancerSection $section, Loadbalancer $record): array
    {
        if ($section !== LoadBalancerSection::VirtualServers) {
            return [];
        }

        $protocol = $record->extra('protocol');

        return [
            'address' => $this->formatAddress($record->address, $record->port),
            'columns' => $protocol !== null && $protocol !== '' ? ['type' => (string) $protocol] : [],
        ];
    }
}
