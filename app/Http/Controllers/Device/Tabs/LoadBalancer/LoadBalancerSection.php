<?php

/**
 * LoadBalancerSection.php
 *
 * The kinds of load balancer objects the tab lists, shared by all vendors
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

use LibreNMS\Enum\LoadBalancerType;

enum LoadBalancerSection: string
{
    case VirtualServers = 'virtual-servers';
    case VirtualServices = 'virtual-services';
    case Pools = 'pools';
    case PoolMembers = 'pool-members';
    case RealServers = 'real-servers';
    case BandwidthControllers = 'bandwidth-controllers';
    case WideIps = 'wide-ips';
    case GslbPools = 'gslb-pools';
    case Certificates = 'certificates';

    public function title(): string
    {
        return $this->loadBalancerType()->pluralLabel();
    }

    public function loadBalancerType(): LoadBalancerType
    {
        return match ($this) {
            self::VirtualServers => LoadBalancerType::VirtualServer,
            self::VirtualServices => LoadBalancerType::VirtualService,
            self::Pools => LoadBalancerType::Pool,
            self::PoolMembers => LoadBalancerType::PoolMember,
            self::RealServers => LoadBalancerType::RealServer,
            self::BandwidthControllers => LoadBalancerType::BandwidthController,
            self::WideIps => LoadBalancerType::WideIp,
            self::GslbPools => LoadBalancerType::GslbPool,
            self::Certificates => LoadBalancerType::Certificate,
        };
    }

    public static function fromType(LoadBalancerType $type): self
    {
        return match ($type) {
            LoadBalancerType::VirtualServer => self::VirtualServers,
            LoadBalancerType::VirtualService => self::VirtualServices,
            LoadBalancerType::Pool => self::Pools,
            LoadBalancerType::PoolMember => self::PoolMembers,
            LoadBalancerType::RealServer => self::RealServers,
            LoadBalancerType::BandwidthController => self::BandwidthControllers,
            LoadBalancerType::WideIp => self::WideIps,
            LoadBalancerType::GslbPool => self::GslbPools,
            LoadBalancerType::Certificate => self::Certificates,
        };
    }
}
