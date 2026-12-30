<?php

declare(strict_types=1);

namespace LibreNMS\Ports;

use LibreNMS\Enum\IfOperStatus;

/**
 * One poll of an interface. A value left null was not reported.
 */
final class PortSample
{
    public const array COUNTERS = [
        'ifInOctets', 'ifOutOctets', 'ifInErrors', 'ifOutErrors', 'ifInUcastPkts', 'ifOutUcastPkts',
        'ifInNUcastPkts', 'ifOutNUcastPkts', 'ifInDiscards', 'ifOutDiscards', 'ifInUnknownProtos',
        'ifInBroadcastPkts', 'ifOutBroadcastPkts', 'ifInMulticastPkts', 'ifOutMulticastPkts',
    ];

    public ?string $ifName = null;
    public ?string $ifDescr = null;
    public ?string $ifAlias = null;
    public ?IfOperStatus $ifOperStatus = null;
    public ?IfOperStatus $ifAdminStatus = null;
    public ?int $ifLastChange = null;
    /** Link speed in bits per second */
    public ?int $ifSpeed = null;

    /**
     * The reported COUNTERS, each the widest value the device reports.
     * Kept as strings, a Counter64 can exceed PHP_INT_MAX.
     *
     * @var array<string, numeric-string>
     */
    public array $counters = [];

    /** @var array<string, int|string|null> Vendor drop counters, stored in their own RRD */
    public array $drops = [];
}
