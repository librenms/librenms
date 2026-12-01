<?php

/**
 * RRD-specific operations and state.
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
 * @copyright  2026 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.au>
 */

namespace LibreNMS\RRD;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Polling\Measure\Measurement;
use App\Polling\Measure\MeasurementCollection;
use Carbon\Carbon;
use File;
use LibreNMS\Data\Store\MetricNames;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\HostRenameException;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\Exceptions\RrdStoreException;
use LibreNMS\Exceptions\RrdUnknownException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\Util\Rewrite;
use Log;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;

class RrdOperations
{
    private const int FAILURE_THRESHOLD = 3;
    private const int BACKOFF_BASE = 30;
    private const int BACKOFF_MAX = 600;

    private int $consecutiveErrors = 0;
    private int $trips = 0;
    private int $suspendedUntil = 0;
    private ?RrdBackendInterface $backend = null;
    private readonly MeasurementCollection $stats;

    public function __construct()
    {
        $this->stats = new MeasurementCollection();
    }

    public function getStats(): MeasurementCollection
    {
        return $this->stats;
    }

    private function backend(): RrdBackendInterface
    {
        return $this->backend ??= resolve(RrdBackendInterface::class);
    }

    public function isSuspended(): bool
    {
        if (Carbon::now()->getTimestamp() >= $this->suspendedUntil) {
            return false;
        }

        if (! LibrenmsConfig::get('hide_rrd_disabled')) {
            Log::debug('[%rRRD Disabled%n]', ['color' => true]);
        }

        return true;
    }

    public function recordSuccess(Device $device): void
    {
        if ($this->trips > 0) {
            Eventlog::log('RRD updates resumed', $device, 'rrd', Severity::Ok);
        }

        $this->consecutiveErrors = 0;
        $this->trips = 0;
    }

    public function recordStoreFailure(RrdStoreException $e, Device $device): void
    {
        // Once tripped, a single failed retry re-trips with a longer backoff.
        if (++$this->consecutiveErrors < self::FAILURE_THRESHOLD && $this->trips === 0) {
            return;
        }

        $backoff = min(self::BACKOFF_BASE * 2 ** $this->trips, self::BACKOFF_MAX);
        $this->trips++;
        $this->suspendedUntil = Carbon::now()->getTimestamp() + $backoff;

        Eventlog::log("RRD updates suspended for {$backoff}s, too many errors. Final error: " . $e->getMessage(), $device, 'rrd', Severity::Error);
    }

    public function create(RrdPath $rrd, RrdDefinition $definition): void
    {
        $stat = Measurement::start('create');
        $this->backend()->create($rrd, $definition);
        $this->stats->record($stat->end());
    }

    /**
     * @param  array<int|float|string|null>  $values
     *
     * @throws RrdException
     */
    public function update(RrdPath $rrd, array $values, ?int $timestamp = null): void
    {
        if ($this->isSuspended()) {
            return;
        }

        $stat = Measurement::start('update');
        $this->backend()->update($rrd, array_values($values), $timestamp);
        $this->stats->record($stat->end());
    }

    /**
     * @param  array<string, array{min?: int|float|null, max?: int|float|null}>  $limits
     */
    public function tune(RrdPath $rrd, array $limits): bool
    {
        if ($this->isSuspended() || empty($limits)) {
            return false;
        }

        $stat = Measurement::start('other');
        try {
            $this->backend()->tune($rrd, $limits);

            return true;
        } catch (RrdException $e) {
            if (! $e instanceof RrdNotFoundException) {
                Log::debug('RRD tune failed: ' . $e->getMessage());
            }

            return false;
        } finally {
            $this->stats->record($stat->end());
        }
    }

    public function portName(int $port_id, ?string $suffix = null): string
    {
        return "port-id$port_id" . (empty($suffix) ? '' : '-' . $suffix);
    }

    /**
     * rename an rrdfile, can only be done on the LibreNMS server hosting the rrd files
     *
     * @param  Device  $device  Device model
     * @param  string|array<string|int>  $oldname  RRD name array as used with rrd_name()
     * @param  string|array<string|int>  $newname  RRD name array as used with rrd_name()
     * @return bool indicating rename success or failure
     */
    public function renameFile(Device $device, string|array $oldname, string|array $newname): bool
    {
        $oldpath = $this->name($device->hostname, $oldname);
        $newpath = $this->name($device->hostname, $newname);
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

        if (LibrenmsConfig::get('rrdcached') && ! is_file($oldrrd) && ! $this->checkRrdExists($newpath) && $this->checkRrdExists($oldpath)) {
            Eventlog::log("Unable to rename {$oldpath->relativePath()} to {$newpath->relativePath()} on remote rrdcached server, rename manually to keep history", $device, 'poller', Severity::Warning);
        }

        return true;
    }

    /**
     * Public function to return the RRD filename for a given host and file
     *
     * @param  string|array<string|int>  $filename  the rrd filename, will be joined with - if an array
     */
    public function name(string $hostname, array|string $filename): RrdPath
    {
        return RrdPath::make($hostname, (is_array($filename) ? implode('-', $filename) : $filename) . '.rrd');
    }

    public function metricName(MetricIdentity $metric): RrdPath
    {
        return $this->name($metric->group(), [$metric->measurement, ...array_values($metric->tagsInGroup())]);
    }

    /**
     * @return list<RrdPath>
     */
    public function metricNames(MetricIdentity $metric): array
    {
        if ($metric->group() === '') {
            return [];
        }

        $names = app(MetricNames::class);
        $paths = [$this->metricName($metric)];

        if ($legacy = $names->legacyOf($metric)) {
            $legacyPath = $this->name($metric->group(), $legacy->rrdNameOf($metric) ?? $legacy->measurement);
            if ($legacyPath->relativePath() !== $paths[0]->relativePath()) {
                $paths[] = $legacyPath;
            }
        }

        return $names->isCanonical() ? $paths : array_reverse($paths);
    }

    /**
     * @param  string|string[]  $prefix
     * @return string[]
     */
    public function getRrdFiles(string $hostname, string|array $prefix = ''): array
    {
        $prefix = self::safeName(is_array($prefix) ? implode('-', $prefix) : $prefix);

        if ($this->backend()->remote()) {
            $stat = Measurement::start('other');
            try {
                $paths = $this->backend()->list($hostname, $prefix);
            } finally {
                $this->stats->record($stat->end());
            }
        } else {
            $files = glob(RrdPath::make($hostname)->fullPath() . DIRECTORY_SEPARATOR . $prefix . '*.rrd') ?: [];
            $paths = array_map(fn (string $file) => RrdPath::make($hostname, basename($file)), $files);
        }

        $files = array_map(fn (RrdPath $path) => $path->relativePath(), $paths);
        sort($files);

        return $files;
    }

    /**
     * Get array of rrd files for specific application.
     *
     * @param  array<string, mixed>  $device  device for which we get the rrd's
     * @param  int  $app_id  application id on the device
     * @param  string  $app_name  name of app to be searched
     * @param  string|null  $category  which category of graphs are searched
     * @return list<string> array of rrd files for this host
     */
    public function getRrdApplicationArrays($device, $app_id, $app_name, $category = null): array
    {
        $entries = [];
        $separator = '-';
        $pattern = $category
            ? sprintf('%s-%s-%s-%s', 'app', $app_name, $app_id, $category)
            : sprintf('%s-%s-%s', 'app', $app_name, $app_id);
        $offset = substr_count($app_name, $separator);

        foreach ($this->getRrdFiles($device['hostname']) as $rrd) {
            if (str_contains($rrd, $pattern)) {
                $filename = basename($rrd, '.rrd');
                $entry = explode($separator, $filename, 4 + $offset)[3 + $offset];
                if ($entry) {
                    $entries[] = $entry;
                }
            }
        }

        return $entries;
    }

    /**
     * Checks if the rrd file exists on the server
     *
     * @throws RrdException if the remote probe fails
     */
    public function checkRrdExists(RrdPath $rrdpath): bool
    {
        if (! $this->backend()->remote()) {
            return is_file($rrdpath->fullPath());
        }

        $stat = Measurement::start('other');
        try {
            $this->backend()->last($rrdpath);

            return true;
        } catch (RrdNotFoundException) {
            return false;
        } catch (ProcessException $e) {
            throw new RrdUnknownException('RRD existence probe failed: ' . $e->getMessage(), previous: $e);
        } finally {
            $this->stats->record($stat->end());
        }
    }

    public static function checkDirExists(RrdPath $rrdpath): bool
    {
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

    public function purge(?string $hostname, string $prefix): void
    {
        if (empty($hostname)) {
            Log::error("Could not purge rrd $prefix, empty hostname");

            return;
        }

        foreach (glob(RrdPath::make($hostname, $prefix)->fullPath() . '*.rrd') as $rrd) {
            unlink($rrd);
        }
    }

    public static function safeName(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9,._\-]/', '_', $name);
    }

    public static function initStorage(Device $device): void
    {
        if (LibrenmsConfig::get('rrd.enable', true)) {
            self::checkDirExists(RrdPath::make($device->hostname));
        }
    }

    public static function renameDevice(Device $device, string $oldName, string $newName): bool
    {
        $new_rrd_dir = RrdPath::make($newName)->fullPath();
        $old_rrd_dir = RrdPath::make($oldName)->fullPath();

        if (is_dir($new_rrd_dir)) {
            $device->hostname = $oldName;
            Eventlog::log("Renaming of $oldName failed due to existing RRD folder for $newName", $device, 'system', Severity::Error);

            throw new HostRenameException("Renaming of $oldName failed due to existing RRD folder for $newName");
        }

        return ! is_dir($old_rrd_dir) || rename($old_rrd_dir, $new_rrd_dir);
    }

    public static function deleteDevice(string $hostname): void
    {
        $host_dir = RrdPath::make($hostname)->fullPath();
        if (! File::deleteDirectory($host_dir) && File::exists($host_dir)) {
            Log::debug("Could not delete RRD files for: $hostname");
        }
    }

    /**
     * Remove invalid characters from the rrd description
     *
     * @param  string  $descr
     */
    public static function safeDescr($descr): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9,._\-\/\ ]/', ' ', $descr);
    }

    /**
     * Escapes strings and sets them to a fixed length for use with RRDtool
     *
     * @param  string  $descr  the string to escape
     * @param  int  $length  if passed, string will be padded and trimmed to exactly this length (after rrdtool unescapes it)
     */
    public static function fixedSafeDescr($descr, $length): string
    {
        $result = Rewrite::shortenIfName($descr);
        $result = str_replace(["'", '"', "\n", "\r"], '', $result);

        if (is_numeric($length)) {
            $substr_count_length = $length <= 0 ? null : min(strlen($descr), $length);
            $extra = substr_count($descr, ':', 0, $substr_count_length);
            $result = substr(str_pad($result, $length), 0, $length + $extra);
            if ($extra > 0) {
                $result = substr($result, 0, -1 * $extra);
            }
        }

        return str_replace(':', '\:', $result) . ' ';
    }
}
