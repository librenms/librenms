<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

enum SnmpOidOutput
{
    case Full;
    case Numeric;
    case Module;
    case Suffix;
    case Ucd;
}
