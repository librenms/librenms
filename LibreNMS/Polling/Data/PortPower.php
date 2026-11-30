<?php

namespace LibreNMS\Polling\Data;

use LibreNMS\Util\Number;

/**
 * Power over ethernet usage of one port, in milliwatts
 */
final readonly class PortPower
{
    public int|float|null $allocated;
    public int|float|null $available;
    public int|float|null $consumption;
    public int|float|null $peak;

    public function __construct(mixed $allocated, mixed $available, mixed $consumption, mixed $peak)
    {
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

    private static function milliwatts(mixed $value): int|float|null
    {
        return is_numeric($value) ? Number::cast($value) : null;
    }
}
