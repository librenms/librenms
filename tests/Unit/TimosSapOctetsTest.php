<?php

/*
 * TimosSapOctetsTest.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\Tests\Unit;

use LibreNMS\OS\Timos;
use LibreNMS\Tests\TestCase;

final class TimosSapOctetsTest extends TestCase
{
    public function testStatsAreSummed(): void
    {
        $this->assertSame(700, Timos::sapOctets(['lo' => '400', 'hi' => '300'], 'lo', 'hi'));
    }

    public function testMissingStatCountsAsZero(): void
    {
        $this->assertSame(400, Timos::sapOctets(['lo' => '400'], 'lo', 'hi'));
    }

    public function testCounter64MaximumCountsAsZero(): void
    {
        $this->assertSame(200, Timos::sapOctets(['lo' => '18446744073709551615', 'hi' => '200'], 'lo', 'hi'));
    }
}
