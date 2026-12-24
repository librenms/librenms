<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\DB\SyncsModels;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\OS\Iosxe;
use LibreNMS\Tests\InMemoryDbTestCase;
use PHPUnit\Framework\Attributes\TestDox;
use ReflectionMethod;

final class CiscoSensorLimitsTest extends InMemoryDbTestCase
{
    use SyncsModels;

    #[TestDox('Resetting custom limits clears a low limit that equals the high limit')]
    public function testResetClearsDiscardedLowLimits(): void
    {
        $device = Device::factory()->create(['os' => 'iosxe']);
        $sensor = $this->discoveredSensor($device);
        $sensor->fill(['sensor_limit_low' => 0.2, 'sensor_limit_low_warn' => 0.2]);
        $sensor->sensor_custom = 'Reset';
        $device->sensors()->save($sensor);

        $this->syncModels($device->refresh(), 'sensors', new Collection([$this->discoveredSensor($device)]));

        $sensor->refresh();
        $this->assertSame('No', $sensor->sensor_custom);
        $this->assertNull($sensor->sensor_limit_low);
        $this->assertNull($sensor->sensor_limit_low_warn);
        $this->assertEqualsWithDelta(0.131, $sensor->sensor_limit_warn, 0.0001);
        $this->assertEqualsWithDelta(0.131, $sensor->sensor_limit, 0.0001);
    }

    /**
     * A bias current sensor as reported by a WS-C4500X-16, all thresholds have the same value
     */
    private function discoveredSensor(Device $device): Sensor
    {
        $sensor = new Sensor([
            'device_id' => $device->device_id,
            'poller_type' => 'snmp',
            'sensor_class' => 'current',
            'sensor_oid' => '.1.3.6.1.4.1.9.9.91.1.1.1.1.4.1128',
            'sensor_index' => '1128',
            'sensor_type' => 'cisco-entity-sensor',
            'sensor_descr' => 'Te1/1/16 Bias Current',
            'sensor_divisor' => 10000,
            'sensor_multiplier' => 1,
            'sensor_current' => 0.0061,
        ]);

        $thresholds = [];
        foreach ([['major', 'greaterOrEqual'], ['minor', 'greaterOrEqual'], ['minor', 'lessOrEqual'], ['major', 'lessOrEqual']] as $index => [$severity, $relation]) {
            $thresholds[$index + 1] = [
                'CISCO-ENTITY-SENSOR-MIB::entSensorThresholdSeverity' => $severity,
                'CISCO-ENTITY-SENSOR-MIB::entSensorThresholdRelation' => $relation,
                'CISCO-ENTITY-SENSOR-MIB::entSensorThresholdValue' => 1310,
            ];
        }

        $deviceArray = $device->toArray();
        (new ReflectionMethod(Iosxe::class, 'fillCiscoEntitySensorLimits'))
            ->invoke(OS::make($deviceArray), $sensor, SensorType::Current, $thresholds);

        return $sensor;
    }
}
