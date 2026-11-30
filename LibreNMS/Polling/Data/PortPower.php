<?php

namespace LibreNMS\Polling\Data;

use LibreNMS\Enum\PoeStatus;
use LibreNMS\Util\Number;

/**
 * Power over Ethernet readings in milliwatts and reported PoE status of one port.
 */
final readonly class PortPower
{
    public int|float|null $allocated;
    public int|float|null $available;
    public int|float|null $consumption;
    public int|float|null $peak;

    public function __construct(
        mixed $allocated = null,
        mixed $available = null,
        mixed $consumption = null,
        mixed $peak = null,
        public ?PoeStatus $status = null,
        public ?bool $enabled = null,
    ) {
        $this->allocated = self::milliwatts($allocated);
        $this->available = self::milliwatts($available);
        $this->consumption = self::milliwatts($consumption);
        $this->peak = self::milliwatts($peak);
    }

    /**
     * @return array{PortPwrAllocated: int|float|null, PortPwrAvailable: int|float|null, PortConsumption: int|float|null, PortMaxPwrDrawn: int|float|null}
     */
    public function fields(): array
    {
        return [
            'PortPwrAllocated' => $this->allocated,
            'PortPwrAvailable' => $this->available,
            'PortConsumption' => $this->consumption,
            'PortMaxPwrDrawn' => $this->peak,
        ];
    }

    public static function adminEnabled(int|string|null $value): ?bool
    {
        return match ((string) $value) {
            '1' => true,
            '2' => false,
            default => null,
        };
    }

    private static function milliwatts(mixed $value): int|float|null
    {
        return is_numeric($value) && $value >= 0 ? Number::cast($value) : null;
    }
}
