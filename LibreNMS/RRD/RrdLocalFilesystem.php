<?php

/**
 * RrdLocalFilesystem.php
 *
 * Manages RRD files on the local LibreNMS server.
 *
 * This class only performs filesystem operations on local RRD files and directories.
 * It does not operate on files stored on a remote rrdcached server.
 * Path input is checked syntactically; symlinks are not confined to the RRD directory.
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
 *
 * @copyright  2026 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.au>
 */

namespace LibreNMS\RRD;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use File;
use InvalidArgumentException;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\HostRenameException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use Log;

final readonly class RrdLocalFilesystem
{
    private function __construct()
    {
    }

    /**
     * Check whether an RRD file exists.
     */
    public static function fileExists(RrdPath $rrdpath): bool
    {
        self::validateRrdPath($rrdpath);

        return is_file($rrdpath->fullPath());
    }

    /**
     * Get RRD files matching a hostname and optional prefix.
     *
     * @param  string|string[]  $prefix
     * @return list<RrdPath>
     */
    public static function getRrdFiles(string $hostname, string|array $prefix = ''): array
    {
        self::validateHostname($hostname);
        $prefix = Rrd::safeName(is_array($prefix) ? implode('-', $prefix) : $prefix);
        self::validatePathInput($prefix);
        $files = glob(RrdPath::make($hostname)->fullPath() . DIRECTORY_SEPARATOR . $prefix . '*.rrd') ?: [];

        return array_map(fn (string $file): RrdPath => RrdPath::make($hostname, basename($file)), $files);
    }

    /**
     * Rename an RRD file. This can only be done on the LibreNMS server hosting the RRD files.
     *
     * @param  string|array<string|int>  $oldname  RRD name array as used with rrd_name()
     * @param  string|array<string|int>  $newname  RRD name array as used with rrd_name()
     */
    public static function renameFile(Device $device, string|array $oldname, string|array $newname): bool
    {
        self::validateHostname($device->hostname);
        self::validatePathInput(is_array($oldname) ? implode('-', $oldname) : $oldname);
        self::validatePathInput(is_array($newname) ? implode('-', $newname) : $newname);
        $oldpath = Rrd::name($device->hostname, $oldname);
        $newpath = Rrd::name($device->hostname, $newname);
        $oldrrd = $oldpath->fullPath();
        $newrrd = $newpath->fullPath();

        if (is_file($oldrrd) && ! is_file($newrrd)) {
            if (rename($oldrrd, $newrrd)) {
                Eventlog::log("Renamed $oldrrd to $newrrd", $device, 'poller', Severity::Ok);

                return true;
            }

            Eventlog::log("Failed to rename $oldrrd to $newrrd", $device, 'poller', Severity::Error);

            return false;
        }

        if (app(RrdBackendInterface::class)->remote() && ! is_file($oldrrd) && ! Rrd::checkRrdExists($newpath) && Rrd::checkRrdExists($oldpath)) {
            Eventlog::log("Unable to rename {$oldpath->relativePath()} to {$newpath->relativePath()} on remote rrdcached server, rename manually to keep history", $device, 'poller', Severity::Warning);
        }

        return true;
    }

    /**
     * Ensure the RRD directory exists and is available.
     */
    public static function checkDirExists(RrdPath $rrdpath): bool
    {
        if (! LibrenmsConfig::get('rrd.enable', true)) {
            return false;
        }

        if (app(RrdBackendInterface::class)->remote()) {
            return true;
        }

        self::validateRrdPath($rrdpath);
        $rrd_dir = $rrdpath->fullPath();
        if (is_dir($rrd_dir)) {
            return true;
        }

        if (@mkdir($rrd_dir, 0775, true) || is_dir($rrd_dir)) {
            Log::info("Created directory : $rrd_dir");

            return true;
        }

        if (LibrenmsConfig::get('rrdcached')) {
            Log::debug("Could not create local rrd directory: $rrd_dir");

            return true;
        }

        Log::error("Failed to create rrd directory: $rrd_dir");

        return false;
    }

    /**
     * Delete RRD files matching a hostname and prefix.
     */
    public static function purgeFiles(?string $hostname, string $prefix): void
    {
        if (empty($hostname)) {
            Log::error("Could not purge rrd $prefix, empty hostname");

            return;
        }

        self::validateHostname($hostname);
        self::validatePathInput($prefix);
        foreach (glob(RrdPath::make($hostname, $prefix)->fullPath() . '*.rrd') as $rrd) {
            unlink($rrd);
        }
    }

    /**
     * Rename an RRD device directory using the device's changed and original hostnames.
     */
    public static function renameDevice(Device $device): void
    {
        if (! $device->isDirty('hostname')) {
            throw new HostRenameException('Cannot rename RRD directory without a hostname change');
        }

        $oldName = (string) $device->getOriginal('hostname');
        $newName = (string) $device->hostname;

        self::validateHostname($oldName);
        self::validateHostname($newName);
        $new_rrd_dir = RrdPath::make($newName)->fullPath();
        $old_rrd_dir = RrdPath::make($oldName)->fullPath();

        if (is_dir($new_rrd_dir)) {
            $device->hostname = $oldName;
            Eventlog::log("Renaming of $oldName failed due to existing RRD folder for $newName", $device, 'system', Severity::Error);

            throw new HostRenameException("Renaming of $oldName failed due to existing RRD folder for $newName");
        }

        if (is_dir($old_rrd_dir) && ! @rename($old_rrd_dir, $new_rrd_dir)) {
            $device->hostname = $oldName;
            Eventlog::log("Renaming of $oldName failed because the RRD directory rename failed", $device, 'system', Severity::Error);

            throw new HostRenameException("Renaming of $oldName failed");
        }
    }

    /**
     * Delete the RRD directory and all files for a device.
     */
    public static function purgeDirectory(string $hostname): void
    {
        self::validateHostname($hostname);
        $host_dir = RrdPath::make($hostname)->fullPath();
        if (! File::deleteDirectory($host_dir) && File::exists($host_dir)) {
            Log::debug("Could not delete RRD files for: $hostname");
        }
    }

    /**
     * Require a non-empty hostname without path separators after removing IPv6 brackets.
     */
    private static function validateHostname(string $hostname): void
    {
        $hostname = trim($hostname, '[]');
        self::validatePathInput($hostname);

        // Reject empty hostnames and hostnames containing path separators.
        if ($hostname === '' || str_contains($hostname, '/') || str_contains($hostname, '\\')) {
            throw new InvalidArgumentException('Invalid RRD hostname');
        }
    }

    /**
     * Reject absolute paths, traversal and null bytes; an empty prefix is allowed.
     */
    private static function validatePathInput(string $input): void
    {
        $path = str_replace('\\', '/', $input);

        // Reject null bytes, absolute paths, and Windows drive letters.
        if (str_contains($input, "\0")
            || str_starts_with($path, '/')
            || preg_match('/^[a-zA-Z]:\//', $path)) {
            throw new InvalidArgumentException('Invalid RRD path component');
        }

        // Reject path traversal components like '.' and '..'.
        foreach (explode('/', $path) as $component) {
            if ($component === '.' || $component === '..') {
                throw new InvalidArgumentException('Invalid RRD path component');
            }
        }
    }

    /**
     * Validate each component of an already-sanitized relative RRD path.
     */
    private static function validateRrdPath(RrdPath $path): void
    {
        foreach (explode(DIRECTORY_SEPARATOR, $path->relativePath()) as $component) {
            self::validateHostname($component);
        }
    }
}
