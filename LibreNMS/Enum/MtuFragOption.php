<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

/**
 * How the MTU test handles packets that need fragmentation
 */
enum MtuFragOption: string
{
    case Default = 'default'; // system setting
    case PMTU = 'pmtu'; // fragment after path MTU discovery
    case Allow = 'allow'; // routers may fragment
    case Deny = 'deny'; // never fragment
}
