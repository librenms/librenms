<?php

namespace App\Discovery;

use App\Models\Customoid;
use App\Models\Device;
use App\Models\Sensor as SensorModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\SensorType;
use LibreNMS\Util\Oid;
use Rrd;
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
        return $this->device->customoids()->where('customoid_passed', 1)->get()->toBase()->map($this->toSensor(...))->filter()->values();
    }

    /**
     * Polled values are matched by numeric oid, null when the MIB of the oid is unknown
     */
    public function numericOid(string $oid): ?string
    {
        $numeric = SnmpQuery::device($this->device)->numeric()->translate($oid);

        return Oid::of($numeric)->isNumeric() ? $numeric : null;
    }

    /**
     * Apply changed custom OIDs without waiting for discovery
     */
    public function sync(): void
    {
        $this->updateClasses();

        $collector = new Sensor($this->device->unsetRelation('sensors'));
        $this->discover()->each($collector->discover(...));
        $collector->sync(sensor_source: self::SOURCE);
    }

    /**
     * The class is part of what identifies a sensor, change it first to keep the sensor and its history
     */
    private function updateClasses(): void
    {
        $classes = $this->device->customoids()->pluck('customoid_class', 'customoid_id');

        foreach ($this->device->sensors()->where('sensor_source', self::SOURCE)->get() as $sensor) {
            $sensor->setRelation('device', $this->device);
            $oldName = $this->rrdName($sensor);
            $sensor->sensor_class = $classes[$sensor->sensor_index] ?? $sensor->sensor_class;

            if ($sensor->isDirty('sensor_class')) {
                Rrd::renameFile($this->device, $oldName, $this->rrdName($sensor));
                $sensor->save();
            }
        }
    }

    /**
     * @return list<string>
     */
    private function rrdName(SensorModel $sensor): array
    {
        $metric = $sensor->metricIdentity('sensor');

        return [$metric->measurement, ...array_map(strval(...), array_values($metric->tagsInGroup()))];
    }

    private function toSensor(Customoid $customoid): ?SensorModel
    {
        // a MIB that is no longer available must not remove a working sensor
        $oid = $this->numericOid($customoid->customoid_oid)
            ?? $this->device->sensors()->where('sensor_source', self::SOURCE)->where('sensor_index', (string) $customoid->customoid_id)->value('sensor_oid');
        if ($oid === null) {
            Log::error("Unable to translate custom OID $customoid->customoid_descr: $customoid->customoid_oid");

            return null;
        }

        $unit = $customoid->customoid_unit;
        $showUnit = $unit && SensorType::tryFrom($customoid->customoid_class)?->unit() === '';

        $sensor = new SensorModel([
            'poller_type' => 'snmp',
            'sensor_class' => $customoid->customoid_class,
            'device_id' => $this->device->device_id,
            'sensor_oid' => $oid,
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
