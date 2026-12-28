<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Util;

use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Compare;
use PHPUnit\Framework\Attributes\DataProvider;

final class CompareTest extends TestCase
{
    #[DataProvider('equalValues')]
    public function testEquality(mixed $a, mixed $b, bool $equal): void
    {
        $this->assertSame($equal, Compare::values($a, $b, '='));
        $this->assertSame(! $equal, Compare::values($a, $b, '!='));
        $this->assertSame($equal, Compare::values($a, $b, '=='));
        $this->assertSame(! $equal, Compare::values($a, $b, '!=='));
    }

    /**
     * @return array<string, array{mixed, mixed, bool}>
     */
    public static function equalValues(): array
    {
        return [
            'numeric string' => ['5', 5, true],
            'decimals' => ['5.0', 5, true],
            'number with unit' => ['5 V', 5, true],
            'no value is 0' => [null, 0, true],
            'empty is 0' => ['', 0, true],
            'same text' => ['N/A', 'N/A', true],
            '0 is not text' => ['0', 'N/A', false],
            'text is not 0' => ['N/A', 0, false],
        ];
    }

    public function testTextIsLowerThanNumbers(): void
    {
        $this->assertTrue(Compare::values('N/A', 5, '<'));
        $this->assertFalse(Compare::values('N/A', 5, '>'));
    }
}
