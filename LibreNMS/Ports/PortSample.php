<?php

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

    // Counters hold the widest value the device reports. Counter64 values can exceed PHP_INT_MAX.
    public int|string|null $ifInOctets = null;
    public int|string|null $ifOutOctets = null;
    public int|string|null $ifInErrors = null;
    public int|string|null $ifOutErrors = null;
    public int|string|null $ifInUcastPkts = null;
    public int|string|null $ifOutUcastPkts = null;
    public int|string|null $ifInNUcastPkts = null;
    public int|string|null $ifOutNUcastPkts = null;
    public int|string|null $ifInDiscards = null;
    public int|string|null $ifOutDiscards = null;
    public int|string|null $ifInUnknownProtos = null;
    public int|string|null $ifInBroadcastPkts = null;
    public int|string|null $ifOutBroadcastPkts = null;
    public int|string|null $ifInMulticastPkts = null;
    public int|string|null $ifOutMulticastPkts = null;

    /** @var array<string, int|string|null> Vendor drop counters, stored in their own RRD */
    public array $drops = [];

    /**
     * The reported counters, without values that are not a counter.
     *
     * @return array<value-of<self::COUNTERS>, numeric-string>
     */
    public function counters(): array
    {
        $counters = [];
        foreach (self::COUNTERS as $field) {
            $value = (string) $this->$field;
            if (ctype_digit($value)) {
                $counters[$field] = $value;
            }
        }

        return $counters;
    }
}
