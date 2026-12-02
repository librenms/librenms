<?php

declare(strict_types=1);

/**
 * Rrd.php
 *
 * -Description-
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

use App\Data\TimeSeries\MetricIdentity;
use App\Models\Device;
use App\Polling\Measure\MeasurementCollection;
use LibreNMS\Exceptions\RrdStoreException;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdFileManager;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\RRD\RrdOperations;
use LibreNMS\RRD\RrdPath;
use Mockery;
use Mockery\MockInterface;

class Rrd
{
    private static function operations(): RrdOperations
    {
        return app(RrdOperations::class);
    }

    public static function getStats(): MeasurementCollection
    {
        return self::operations()->getStats();
    }

    public static function isSuspended(): bool
    {
        return self::operations()->isSuspended();
    }

    public static function recordSuccess(Device $device): void
    {
        self::operations()->recordSuccess($device);
    }

    public static function recordStoreFailure(RrdStoreException $e, Device $device): void
    {
        self::operations()->recordStoreFailure($e, $device);
    }

    public static function create(RrdPath $rrd, RrdDefinition $definition): void
    {
        self::operations()->create($rrd, $definition);
    }

    public static function update(RrdPath $rrd, array $values, ?int $timestamp = null): void
    {
        self::operations()->update($rrd, $values, $timestamp);
    }

    public static function tune(RrdPath $rrd, array $limits): bool
    {
        return self::operations()->tune($rrd, $limits);
    }

    public static function portName(int $port_id, ?string $suffix = null): string
    {
        return RrdNaming::portName($port_id, $suffix);
    }

    public static function renameFile(Device $device, string|array $oldname, string|array $newname): bool
    {
        return RrdFileManager::renameFile($device, $oldname, $newname);
    }

    public static function name(string $hostname, array|string $filename): RrdPath
    {
        return RrdNaming::name($hostname, $filename);
    }

    public static function metricName(MetricIdentity $metric): RrdPath
    {
        return RrdNaming::metricName($metric);
    }

    /**
     * @return list<RrdPath>
     */
    public static function metricNames(MetricIdentity $metric): array
    {
        return RrdNaming::metricNames($metric);
    }

    /**
     * @param  string|string[]  $prefix
     * @return string[]
     */
    public static function getRrdFiles(string $hostname, string|array $prefix = ''): array
    {
        return self::operations()->getRrdFiles($hostname, $prefix);
    }

    public static function getRrdApplicationArrays($device, $app_id, $app_name, $category = null): array
    {
        return self::operations()->getRrdApplicationArrays($device, $app_id, $app_name, $category);
    }

    public static function checkRrdExists(RrdPath $rrdpath): bool
    {
        return self::operations()->checkRrdExists($rrdpath);
    }

    public static function checkDirExists(RrdPath $rrdpath): bool
    {
        return RrdFileManager::checkDirExists($rrdpath);
    }

    public static function purge(?string $hostname, string $prefix): void
    {
        RrdFileManager::purge($hostname, $prefix);
    }

    public static function safeName(string $name): string
    {
        return RrdNaming::safeName($name);
    }

    public static function initStorage(Device $device): void
    {
        RrdFileManager::initStorage($device);
    }

    public static function renameDevice(Device $device, string $oldName, string $newName): bool
    {
        return RrdFileManager::renameDevice($device, $oldName, $newName);
    }

    public static function deleteDevice(string $hostname): void
    {
        RrdFileManager::deleteDevice($hostname);
    }

    public static function safeDescr(string $descr): string
    {
        return RrdNaming::safeDescr($descr);
    }

    public static function fixedSafeDescr(string $descr, int $length): string
    {
        return RrdNaming::fixedSafeDescr($descr, $length);
    }

    public static function partialMock(): MockInterface
    {
        $mock = Mockery::mock(app(RrdOperations::class))->makePartial();
        app()->instance(RrdOperations::class, $mock);

        return $mock;
    }

    public static function shouldReceive(...$methods)
    {
        if (! app(RrdOperations::class) instanceof MockInterface) {
            self::partialMock();
        }

        return app(RrdOperations::class)->shouldReceive(...$methods);
    }

    public static function getFacadeRoot(): RrdOperations
    {
        return self::operations();
    }

    public static function clearResolvedInstance(): void
    {
        // Rrd operations are container-managed; no facade state to clear.
    }
}
