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

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Polling\Measure\Measurement;
use App\Polling\Measure\MeasurementCollection;
use Carbon\Carbon;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\Exceptions\RrdStoreException;
use LibreNMS\Exceptions\RrdUnknownException;
use LibreNMS\RRD\Backend\RrdBackendInterface;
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

    public function isRemoteBackend(): bool
    {
        return $this->backend()->remote();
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

    /**
     * @param  string|string[]  $prefix
     * @return string[]
     */
    public function getRrdFiles(string $hostname, string|array $prefix = ''): array
    {
        $prefix = RrdNaming::safeName(is_array($prefix) ? implode('-', $prefix) : $prefix);

        if ($this->isRemoteBackend()) {
            $stat = Measurement::start('other');
            try {
                $paths = $this->backend()->list($hostname, $prefix);
            } finally {
                $this->stats->record($stat->end());
            }
        } else {
            $paths = RrdFileManager::getRrdFiles($hostname, $prefix);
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
        if (! $this->isRemoteBackend()) {
            return RrdFileManager::exists($rrdpath);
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
}
