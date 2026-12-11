<?php

declare(strict_types=1);

namespace LibreNMS\Interfaces\Polling\Sensors;

use App\Models\WirelessSensor;
use LibreNMS\RRD\RrdPath;

interface WirelessSensorRrdSource
{
    /**
     * An existing rrd file to seed a wireless sensor's rrd with when it is created,
     * to keep history when a sensor moves to wireless. Its data source must be named sensor.
     */
    public function wirelessSensorRrdSource(WirelessSensor $sensor): ?RrdPath;
}
