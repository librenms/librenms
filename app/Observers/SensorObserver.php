<?php

namespace App\Observers;

use App\Facades\LibrenmsConfig;
use App\Models\Eventlog;
use App\Models\Sensor;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;

readonly class SensorObserver
{
    private bool $consoleOutputEnabled;

    public function __construct(Application $app)
    {
        $this->consoleOutputEnabled = $app->runningInConsole() && ! $app->runningUnitTests();
    }

    public function saving(Sensor $sensor): void
    {
        if ($this->consoleOutputEnabled && ! $sensor->isDirty()) {
            Log::info('.', ['nlb' => true]);
        }
    }

    public function creating(Sensor $sensor): void
    {
        self::calculateLimits($sensor);
    }

    /**
     * Handle the service "created" event.
     */
    public function created(Sensor $sensor): void
    {
        Eventlog::log('Sensor Added: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr, $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);
        Log::info("$sensor->sensor_descr: Cur $sensor->sensor_current, Low: $sensor->sensor_limit_low, Low Warn: $sensor->sensor_limit_low_warn, Warn: $sensor->sensor_limit_warn, High: $sensor->sensor_limit");

        if ($this->consoleOutputEnabled) {
            Log::info('+', ['nlb' => true]);
        }
    }

    /**
     * Handle the Sensor "updating" event.
     * Custom limits are protected from discovery by Sensor::getSyncProtectedAttributes()
     */
    public function updating(Sensor $sensor): void
    {
        if ($sensor->sensor_custom === 'Reset') {
            // custom limits were removed by a user, use the limits from discovery
            self::calculateLimits($sensor);
            $sensor->sensor_custom = 'No';
        } elseif ($sensor->sensor_custom === 'No') {
            // keep existing limits when discovery does not provide them
            foreach (Sensor::LIMITS as $limit) {
                $sensor->$limit ??= $sensor->getOriginal($limit);
            }

            self::clearUnavailableLimits($sensor);
        }
    }

    public function updated(Sensor $sensor): void
    {
        // log limit changes
        if ($sensor->sensor_custom == 'No') {
            if ($sensor->isDirty('sensor_limit')) {
                Eventlog::log('Sensor High Limit Updated: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr . ' (' . $sensor->sensor_limit . ')', $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);

                if ($this->consoleOutputEnabled) {
                    Log::info('H', ['nlb' => true]);
                }
            }

            if ($sensor->isDirty('sensor_limit_low')) {
                Eventlog::log('Sensor Low Limit Updated: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr . ' (' . $sensor->sensor_limit_low . ')', $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);

                if ($this->consoleOutputEnabled) {
                    Log::info('L', ['nlb' => true]);
                }
            }

            if ($sensor->isDirty('sensor_limit_warn')) {
                Eventlog::log('Sensor Warn High Limit Updated: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr . ' (' . $sensor->sensor_limit_warn . ')', $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);

                if ($this->consoleOutputEnabled) {
                    Log::info('WH', ['nlb' => true]);
                }
            }

            if ($sensor->isDirty('sensor_limit_low_warn')) {
                Eventlog::log('Sensor Warn Low Limit Updated: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr . ' (' . $sensor->sensor_limit_low_warn . ')', $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);

                if ($this->consoleOutputEnabled) {
                    Log::info('WL', ['nlb' => true]);
                }
            }
        }

        if ($this->consoleOutputEnabled) {
            Log::info('U', ['nlb' => true]);
        }

        // only post eventlog when relevant columns change
        if ($sensor->isDirty(['sensor_class', 'sensor_oid', 'sensor_index', 'sensor_type', 'sensor_descr', 'group', 'category', 'sensor_divisor', 'sensor_multiplier', 'entPhysicalIndex', 'entPhysicalIndex_measured', 'user_func'])) {
            Eventlog::log('Sensor Updated: ' . $sensor->sensor_class . ' ' . $sensor->sensor_type . ' ' . $sensor->sensor_index . ' ' . $sensor->sensor_descr, $sensor->device_id, 'sensor', Severity::Notice, $sensor->sensor_id);
        }
    }

    public function deleted(): void
    {
        if ($this->consoleOutputEnabled) {
            Log::info('-', ['nlb' => true]);
        }
    }

    private static function calculateLimits(Sensor $sensor): void
    {
        $guessHigh = $sensor->sensor_limit === null;
        $guessLow = $sensor->sensor_limit_low === null;
        self::clearUnavailableLimits($sensor);

        // fix inverted warn limits
        if ($sensor->sensor_limit_warn !== null && $sensor->sensor_limit_low_warn !== null && $sensor->sensor_limit_low_warn > $sensor->sensor_limit_warn) {
            Log::error('Fixing swapped sensor warn limits');

            // Fix high/low thresholds (i.e. on negative numbers)
            [$sensor->sensor_limit_warn, $sensor->sensor_limit_low_warn] = [$sensor->sensor_limit_low_warn, $sensor->sensor_limit_warn];
        }

        if (LibrenmsConfig::get('sensors.guess_limits') && $sensor->sensor_current !== null) {
            $sensor->guessLimits($guessHigh, $guessLow);
        }

        // Fix high/low thresholds (i.e. on negative numbers)
        if ($sensor->sensor_limit !== null && $sensor->sensor_limit_low > $sensor->sensor_limit) {
            Log::error('Fixing swapped sensor limits');

            [$sensor->sensor_limit, $sensor->sensor_limit_low] = [$sensor->sensor_limit_low, $sensor->sensor_limit];
        }
    }

    /**
     * Discovery sets a limit to false when the device reports that it has none, null means it is not known.
     */
    private static function clearUnavailableLimits(Sensor $sensor): void
    {
        foreach (Sensor::LIMITS as $limit) {
            if ($sensor->getAttribute($limit) === false) {
                $sensor->setAttribute($limit, null);
            }
        }
    }
}
