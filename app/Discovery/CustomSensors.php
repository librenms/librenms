<?php

namespace App\Discovery;

use App\Models\Customoid;
use App\Models\Device;
use App\Models\Sensor as SensorModel;
use Illuminate\Support\Collection;
use LibreNMS\Enum\SensorType;
use SnmpQuery;

/**
 * Sensors of the custom OIDs a user added to a device
 */
readonly class CustomSensors
{
    public const string SOURCE = 'custom';

    public function __construct(private Device $device)
    {
    }

    /**
     * @return Collection<int, SensorModel>
     */
    public function discover(): Collection
    {
        return $this->device->customoids()->where('customoid_passed', 1)->get()->toBase()->map($this->toSensor(...));
    }

    /**
     * Apply changed custom OIDs without waiting for discovery
     */
    public function sync(): void
    {
        $collector = new Sensor($this->device->unsetRelation('sensors'));
        $this->discover()->each($collector->discover(...));
        $collector->sync(sensor_source: self::SOURCE);
    }

    private function toSensor(Customoid $customoid): SensorModel
    {
        $unit = $customoid->customoid_unit;
        $showUnit = $unit && SensorType::tryFrom($customoid->customoid_class)?->unit() === '';

        $sensor = new SensorModel([
            'poller_type' => 'snmp',
            'sensor_class' => $customoid->customoid_class,
            'device_id' => $this->device->device_id,
            // polled values are matched by numeric oid
            'sensor_oid' => SnmpQuery::device($this->device)->numeric()->translate($customoid->customoid_oid) ?: $customoid->customoid_oid,
            'sensor_index' => (string) $customoid->customoid_id,
            'sensor_type' => self::SOURCE,
            'sensor_source' => self::SOURCE,
            'sensor_descr' => $customoid->customoid_descr . ($showUnit ? " ($unit)" : ''),
            'sensor_divisor' => $customoid->customoid_divisor,
            'sensor_multiplier' => $customoid->customoid_multiplier,
            'sensor_limit' => $customoid->customoid_limit,
            'sensor_limit_warn' => $customoid->customoid_limit_warn,
            'sensor_limit_low' => $customoid->customoid_limit_low,
            'sensor_limit_low_warn' => $customoid->customoid_limit_low_warn,
            'user_func' => $customoid->user_func,
            'rrd_type' => $customoid->customoid_datatype,
        ]);
        $sensor->sensor_alert = $customoid->customoid_alert;

        return $sensor;
    }
}
