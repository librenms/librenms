<?php

/**
 * UserFuncHelperTest.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use LibreNMS\Tests\TestCase;
use LibreNMS\Util\UserFuncHelper;
use PHPUnit\Framework\Attributes\DataProvider;

final class UserFuncHelperTest extends TestCase
{
    /**
     * V-Solution / V1600D OLTs report optical power as "x mW (y dBm)".
     * extractDbm() must return the dBm value from inside the parentheses,
     * return null when dBm is present without a valid number,
     * and fall back to the already-extracted numeric value when absent.
     *
     * @param  array<string, mixed>  $sensor
     */
    #[DataProvider('extractDbmProvider')]
    public function testExtractDbm(float $extracted, ?string $raw, ?float $expected, array $sensor = []): void
    {
        $helper = new UserFuncHelper($extracted, $raw, $sensor);
        $actual = $helper->extractDbm();

        if ($expected === null) {
            $this->assertNull($actual);
        } else {
            $this->assertEqualsWithDelta($expected, $actual, 0.001);
        }
    }

    /**
     * @return array<string, array{0: float, 1: string|null, 2: float|null, 3?: array<string, int|float>}>
     */
    public static function extractDbmProvider(): array
    {
        return [
            'negative dBm' => [0.0, '0.00 mW (-23.19 dBm)', -23.19],
            'low power' => [0.03, '0.03 mW (-14.61 dBm)', -14.61],
            'no-signal sentinel' => [0.0, '0.00 mW (-30.00 dBm)', -30.0],
            'positive dBm' => [6.55, '6.55 mW (8.16 dBm)', 8.16],
            'leading dot and uppercase DBM' => [0.0, '0.00 mW (-.50 DBM)', -0.5],
            'invalid value with dBm present' => [0.0, '0.00 mW (N/A dBm)', null],
            'scaled with multiplier and divisor' => [0.0, '0.03 mW (-14.61 dBm)', -1.461, ['sensor_multiplier' => 1, 'sensor_divisor' => 10]],
            'empty string' => [0.0, '', 0.0],
            'null raw' => [-12.5, null, -12.5],
            'plain number raw' => [-12.5, '-12.5', -12.5],
        ];
    }
}
