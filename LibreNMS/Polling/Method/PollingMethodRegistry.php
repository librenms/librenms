<?php

namespace LibreNMS\Polling\Method;

use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\Methods\BmcPollingMethod;
use LibreNMS\Polling\Method\Methods\IcmpPollingMethod;
use LibreNMS\Polling\Method\Methods\IpmiPollingMethod;
use LibreNMS\Polling\Method\Methods\PollingMethod;
use LibreNMS\Polling\Method\Methods\ProxmoxApiPollingMethod;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Polling\Method\Methods\UnixAgentPollingMethod;
use LibreNMS\Polling\Method\Methods\UnknownPollingMethod;

/**
 * The polling method implementation for each type.
 */
class PollingMethodRegistry
{
    /**
     * The polling methods by preference, most preferred first.
     * BmcRedfish ('bmc_redfish') belongs between BmcSnmp and BmcIpmi once added.
     *
     * @var list<PollingMethodType>
     */
    public const array ORDER = [
        PollingMethodType::Snmp,
        PollingMethodType::BmcSnmp,
        PollingMethodType::BmcIpmi,
        PollingMethodType::UnixAgent,
        PollingMethodType::Icmp,
        PollingMethodType::ProxmoxApi,
    ];

    /**
     * @return PollingMethod<PollingMethodConfig>
     */
    public function get(PollingMethodType $type): PollingMethod
    {
        return resolve(match ($type) {
            PollingMethodType::BmcSnmp => BmcPollingMethod::class,
            PollingMethodType::Icmp => IcmpPollingMethod::class,
            PollingMethodType::BmcIpmi => IpmiPollingMethod::class,
            PollingMethodType::ProxmoxApi => ProxmoxApiPollingMethod::class,
            PollingMethodType::Snmp => SnmpPollingMethod::class,
            PollingMethodType::UnixAgent => UnixAgentPollingMethod::class,
            PollingMethodType::Unknown => UnknownPollingMethod::class,
        });
    }

    /**
     * Order the methods by preference, methods not in ORDER keep their order after the known ones.
     *
     * @param  array<array-key, PollingMethodType>  $types
     * @return list<PollingMethodType>
     */
    public function ordered(array $types): array
    {
        $types = array_values($types);
        $rank = array_flip(array_map(fn (PollingMethodType $type): string => $type->value, self::ORDER));

        usort($types, fn (PollingMethodType $first, PollingMethodType $second): int => ($rank[$first->value] ?? PHP_INT_MAX) <=> ($rank[$second->value] ?? PHP_INT_MAX));

        return $types;
    }

    /**
     * The stable sensor poller type of a method, used to store and deduplicate sensors.
     */
    public function pollerType(PollingMethodType $type): string
    {
        return match ($type) {
            PollingMethodType::UnixAgent => 'agent',
            PollingMethodType::BmcSnmp => 'bmc',
            PollingMethodType::BmcIpmi => 'ipmi',
            default => $type->value,
        };
    }

    /**
     * The methods with a data source that implements the module interface.
     *
     * @param  class-string  $interface
     * @return list<PollingMethodType>
     */
    public function providing(string $interface): array
    {
        return $this->ordered(array_filter(
            PollingMethodType::cases(),
            fn (PollingMethodType $type): bool => $this->get($type)->providesData($interface),
        ));
    }
}
