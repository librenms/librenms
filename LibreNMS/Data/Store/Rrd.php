<?php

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

namespace LibreNMS\Data\Store;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Facades\Rrd as RrdFacade;
use App\Polling\Measure\MeasurementCollection;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\Exceptions\RrdStoreException;
use LibreNMS\RRD\RrdFileManager;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\RRD\RrdPath;
use Log;

class Rrd extends BaseDatastore
{
    public function getName(): string
    {
        return 'RRD';
    }

    public static function isEnabled(): bool
    {
        return LibrenmsConfig::get('rrd.enable', true);
    }

    public function getStats(): MeasurementCollection
    {
        return RrdFacade::getStats();
    }

    /**
     * @inheritDoc
     */
    public function write(string $measurement, array $fields, array $tags = [], array $meta = []): void
    {
        if (RrdFacade::isSuspended()) {
            return;
        }

        $device_model = $this->getDevice($meta);

        $rrd_name = $meta['rrd_name'] ?? $measurement;
        $metric = $meta['metric'] ?? null;
        if ($metric instanceof MetricIdentity) {
            RrdFileManager::checkDirExists(RrdPath::make($metric->group()));
            $rrd = RrdNaming::metricName($metric);
        } else {
            $rrd = RrdPath::make($device_model->hostname, (is_array($rrd_name) ? implode('-', $rrd_name) : $rrd_name) . '.rrd');
        }

        if (isset($meta['rrd_def'])) {
            $rrd_def = $meta['rrd_def'];
            if (isset($meta['rrd_step'])) {
                $rrd_def = (clone $rrd_def)->setStep((int) $meta['rrd_step']);
            }

            foreach (array_keys($fields) as $key) {
                if (! $rrd_def->isValidDataset($key)) {
                    Log::debug("RRD warning: unused data sent $key");
                }
            }

            // Values must be in the same order as the data sources in the file.
            $values = $rrd_def->orderValues($fields);
        } else {
            $values = array_values($fields);
        }

        try {
            if (! empty($meta['rrd_oldname'])) {
                RrdFileManager::renameFile($device_model, $meta['rrd_oldname'], $rrd_name);
            }

            try {
                RrdFacade::update($rrd, $values);
            } catch (RrdException $e) {
                // rrdcached can lose the stat errno while logging the failure.
                if (! $e instanceof RrdNotFoundException && (
                    ! isset($rrd_def)
                    || ! preg_match('/^rrdcached@.+: stat failed with error 0\.?$/', $e->getMessage())
                    || RrdFacade::checkRrdExists($rrd)
                )) {
                    throw $e;
                }

                if (isset($rrd_def)) {
                    RrdFacade::create($rrd, $rrd_def);
                    RrdFacade::update($rrd, $values);
                }
            }
            RrdFacade::recordSuccess($device_model);
        } catch (RrdStoreException $e) {
            Log::error('RRD Error %r' . $e->getMessage() . '%n', ['color' => true]);
            RrdFacade::recordStoreFailure($e, $device_model);
        } catch (RrdException $e) {
            Log::error('RRD Error %r' . $e->getMessage() . '%n', ['color' => true]);
        }
    }
}
