<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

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

    public function pluralLabel(): string
    {
        return match ($this) {
            self::VirtualServer => __('Virtual Servers'),
            self::VirtualService => __('Virtual Services'),
            self::Pool => __('Pools'),
            self::PoolMember => __('Pool Members'),
            self::RealServer => __('Real Servers'),
            self::BandwidthController => __('Bandwidth Controllers'),
            self::WideIp => __('Wide IPs'),
            self::GslbPool => __('GSLB Pools'),
            self::Certificate => __('Certificates'),
        };
    }

    public function slug(): string
    {
        return match ($this) {
            self::VirtualServer => 'virtual-servers',
            self::VirtualService => 'virtual-services',
            self::Pool => 'pools',
            self::PoolMember => 'pool-members',
            self::RealServer => 'real-servers',
            self::BandwidthController => 'bandwidth-controllers',
            self::WideIp => 'wide-ips',
            self::GslbPool => 'gslb-pools',
            self::Certificate => 'certificates',
        };
    }

    public static function tryFromSlug(?string $slug): ?self
    {
        if ($slug === null) {
            return null;
        }

        return array_find(self::cases(), fn (self $type): bool => $type->slug() === $slug);
    }
}
