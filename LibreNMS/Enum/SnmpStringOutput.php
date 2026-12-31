<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

enum SnmpStringOutput
{
    case Guess;
    case Ascii;
    case Hex;
}
