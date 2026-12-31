<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

enum AddressFamily: string
{
    case IPv4 = 'ipv4';
    case IPv6 = 'ipv6';
}
