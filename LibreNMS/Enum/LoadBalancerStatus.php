<?php

declare(strict_types=1);

namespace LibreNMS\Enum;

enum LoadBalancerStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Error = 'error';
    case Disabled = 'disabled';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Ok => __('Ok'),
            self::Warning => __('Warning'),
            self::Error => __('Error'),
            self::Disabled => __('Disabled'),
            self::Unknown => __('Unknown'),
        };
    }

    public function severity(): Severity
    {
        return match ($this) {
            self::Ok => Severity::Ok,
            self::Warning, self::Disabled => Severity::Warning,
            self::Error => Severity::Error,
            self::Unknown => Severity::Unknown,
        };
    }
}
