<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

use App\Http\Controllers\Device\Tabs\LoadBalancer\LoadBalancerSection;

enum LoadBalancerType: string
{
    case VirtualServer = 'virtual_server';
    case VirtualService = 'virtual_service';
    case Pool = 'pool';
    case PoolMember = 'pool_member';
    case RealServer = 'real_server';
    case BandwidthController = 'bandwidth_controller';
    case WideIp = 'wide_ip';
    case GslbPool = 'gslb_pool';
    case Certificate = 'certificate';

    public function label(): string
    {
        return match ($this) {
            self::VirtualServer => __('Virtual Server'),
            self::VirtualService => __('Virtual Service'),
            self::Pool => __('Pool'),
            self::PoolMember => __('Pool Member'),
            self::RealServer => __('Real Server'),
            self::BandwidthController => __('Bandwidth Controller'),
            self::WideIp => __('Wide IP'),
            self::GslbPool => __('GSLB Pool'),
            self::Certificate => __('Certificate'),
        };
    }

    public function section(): LoadBalancerSection
    {
        return match ($this) {
            self::VirtualServer => LoadBalancerSection::VirtualServers,
            self::VirtualService => LoadBalancerSection::VirtualServices,
            self::Pool => LoadBalancerSection::Pools,
            self::PoolMember => LoadBalancerSection::PoolMembers,
            self::RealServer => LoadBalancerSection::RealServers,
            self::BandwidthController => LoadBalancerSection::BandwidthControllers,
            self::WideIp => LoadBalancerSection::WideIps,
            self::GslbPool => LoadBalancerSection::GslbPools,
            self::Certificate => LoadBalancerSection::Certificates,
        };
    }

    public static function fromSection(LoadBalancerSection $section): self
    {
        return match ($section) {
            LoadBalancerSection::VirtualServers => self::VirtualServer,
            LoadBalancerSection::VirtualServices => self::VirtualService,
            LoadBalancerSection::Pools => self::Pool,
            LoadBalancerSection::PoolMembers => self::PoolMember,
            LoadBalancerSection::RealServers => self::RealServer,
            LoadBalancerSection::BandwidthControllers => self::BandwidthController,
            LoadBalancerSection::WideIps => self::WideIp,
            LoadBalancerSection::GslbPools => self::GslbPool,
            LoadBalancerSection::Certificates => self::Certificate,
        };
    }
}
