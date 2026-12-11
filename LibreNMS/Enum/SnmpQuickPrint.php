<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

enum SnmpQuickPrint
{
    case None;
    case Equals;
    case NoEquals;
}
