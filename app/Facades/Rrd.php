<?php

declare(strict_types=1);

/**
 * Rrd.php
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
 *
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Facades;

use Illuminate\Support\Facades\Facade;
use LibreNMS\RRD\RrdOperations;
use Mockery;
use Mockery\MockInterface;

/**
 * @mixin RrdOperations
 */
class Rrd extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RrdOperations::class;
    }

    public static function partialMock(): MockInterface
    {
        $root = static::getFacadeRoot();
        if ($root instanceof MockInterface) {
            return $root->makePartial();
        }

        $mock = Mockery::mock($root)->makePartial();
        static::swap($mock);

        return $mock;
    }

    public static function shouldReceive(...$methods)
    {
        if (! static::getFacadeRoot() instanceof MockInterface) {
            static::partialMock();
        }

        return parent::shouldReceive(...$methods);
    }
}
