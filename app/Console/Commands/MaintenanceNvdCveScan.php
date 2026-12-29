<?php

/**
 * MaintenanceNvdCveScan.php
 *
 * Scans devices against the NIST NVD for known CVEs affecting the version of
 * software they run. Requests are paced to stay inside NVD's rate limit (much
 * higher with an API key configured in nvd.api_key).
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
 * @copyright  2026 LibreNMS Contributors
 */

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Eventlog;
use App\Services\Nvd\CveMatcher;
use App\Services\Nvd\DeviceVulnerabilityScanner;
use LibreNMS\Enum\Severity;
use Symfony\Component\Console\Input\InputOption;

class MaintenanceNvdCveScan extends LnmsCommand
{
    protected $name = 'maintenance:nvd-cve-scan';

    /** Microseconds to wait between NVD requests, keyed by whether an API key is set. */
    private const int PACE_WITH_KEY = 800000;      // ~1.25 req/s (NVD allows 50 / 30s)
    private const int PACE_WITHOUT_KEY = 6500000;  // ~1 req / 6.5s (NVD allows 5 / 30s)

    public function __construct()
    {
        parent::__construct();

        $this->addOption('device', 'd', InputOption::VALUE_OPTIONAL, 'Scan only this device (id or hostname)');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Scan even if nvd.enabled is off');
    }

    public function handle(DeviceVulnerabilityScanner $scanner): int
    {
        if (LibrenmsConfig::get('nvd.enabled') !== true && ! $this->option('force')) {
            $this->line(trans('commands.maintenance:nvd-cve-scan.disabled', ['setting' => 'nvd.enabled']));

            return 0;
        }

        $devices = $this->devices();
        if ($devices->isEmpty()) {
            $this->warn(trans('commands.maintenance:nvd-cve-scan.no_devices'));

            return 0;
        }

        $pace = LibrenmsConfig::get('nvd.api_key') ? self::PACE_WITH_KEY : self::PACE_WITHOUT_KEY;

        $scanned = 0;
        $vulnerable = 0;
        $first = true;
        $queried = [];

        foreach ($devices as $device) {
            $cpe = DeviceVulnerabilityScanner::cpeForDevice($device);
            if ($cpe === null) {
                continue; // OS has no CPE mapping
            }

            // A version-less device matches nothing and makes no NVD call. Devices
            // sharing an OS and major.minor version hit NVD once (the matcher caches
            // the response and filters per release in code), so only the first of
            // each makes a real request. Pace (and count toward the rate limit) only
            // those fresh requests, keyed on the query granularity; a version-less or
            // already-seen device still scans to refresh its links.
            $queriesNvd = trim((string) $device->version) !== '';
            $key = CveMatcher::queryKey($cpe['part'], $cpe['vendor'], $cpe['product'], $device->version);
            $freshRequest = $queriesNvd && ! isset($queried[$key]);

            if ($freshRequest && ! $first) {
                usleep($pace);
            }
            if ($freshRequest) {
                $first = false;
            }

            try {
                $count = $scanner->scan($device);

                // Mark the key seen only after a successful scan: a failed NVD
                // lookup caches nothing, so a later device sharing the key must
                // make (and pace) a fresh request instead of skipping the wait.
                if ($queriesNvd) {
                    $queried[$key] = true;
                }

                $scanned++;

                if ($count > 0) {
                    $vulnerable++;
                }

                if ($this->output->isVerbose()) {
                    $this->line(sprintf('  %s (%s %s): %d CVE(s)', (string) $device->display, $device->os, $device->version ?: '?', (int) $count));
                }
            } catch (\Throwable $e) {
                Eventlog::log('NVD CVE scan failed: ' . $e->getMessage(), $device, 'nvd', Severity::Error);
                $this->error(sprintf('  %s: %s', (string) $device->display, $e->getMessage()));
            }
        }

        $this->info(trans('commands.maintenance:nvd-cve-scan.done', ['scanned' => $scanned, 'vulnerable' => $vulnerable]));

        return 0;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Device>
     */
    private function devices(): \Illuminate\Support\Collection
    {
        $query = Device::query()->where('disabled', 0);

        if ($filter = $this->option('device')) {
            $query->where(function ($q) use ($filter): void {
                $q->where('device_id', is_numeric($filter) ? (int) $filter : -1)
                    ->orWhere('hostname', $filter)
                    ->orWhere('sysName', $filter);
            });
        }

        return $query->get();
    }
}
