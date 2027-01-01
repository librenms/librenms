<?php

namespace LibreNMS\Polling\Method\DataSources;

use App\Models\Sensor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Interfaces\Discovery\SensorsDiscovery;
use LibreNMS\Interfaces\Polling\SensorsPolling;

final readonly class EyepowerDataSource implements SensorsDiscovery, SensorsPolling
{
    /** @param array<string, array<string, array{string, int|float}>> $readings */
    public function __construct(private array $readings)
    {
    }

    public function discoverSensors(array $types): Collection
    {
        $sensors = new Collection;
        foreach ($types as $type) {
            foreach ($this->readings[$type->value] ?? [] as $index => [$description, $value]) {
                $sensors->push(new Sensor([
                    'sensor_class' => $type->value,
                    'sensor_oid' => '',
                    'sensor_index' => $index,
                    'sensor_type' => 'eyepower',
                    'sensor_descr' => $description,
                    'sensor_divisor' => 1,
                    'sensor_multiplier' => 1,
                    'sensor_current' => $value,
                    'rrd_type' => 'GAUGE',
                ]));
            }
        }

        return $sensors;
    }

    public function pollSensors(EloquentCollection $sensors): array
    {
        $values = [];
        foreach ($sensors as $sensor) {
            $value = $this->readings[$sensor->sensor_class][$sensor->sensor_index][1] ?? null;
            if ($value !== null) {
                $values[$sensor->sensor_id] = $value;
            }
        }

        return $values;
    }
}
