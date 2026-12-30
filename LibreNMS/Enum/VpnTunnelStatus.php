<?php

namespace LibreNMS\Enum;

/**
 * Operational state of a VPN tunnel, independent of the names each vendor uses
 */
enum VpnTunnelStatus: string
{
    case Active = 'active';
    case Idle = 'idle';
    case Negotiating = 'negotiating';
    case Down = 'down';
    case Disabled = 'disabled';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Idle => __('Idle'),
            self::Negotiating => __('Negotiating'),
            self::Down => __('Down'),
            self::Disabled => __('Disabled'),
            self::Unknown => __('Unknown'),
        };
    }

    public function severity(): Severity
    {
        return match ($this) {
            self::Active => Severity::Ok,
            self::Idle => Severity::Info,
            self::Negotiating => Severity::Warning,
            self::Down => Severity::Error,
            self::Disabled, self::Unknown => Severity::Unknown,
        };
    }
}
