<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;

final class CiscoSensorLimitsTest extends InMemoryDbTestCase
{
    public function testResetClearsLowLimitsEqualToTheHighLimits(): void
    {
        $device = Device::factory()->create(['os' => 'iosxe']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);
        $this->fakeBiasCurrentSensor();
        $deviceArray = $device->toArray();
        $os = OS::make($deviceArray);

        new Sensors()->discover($os);
        $sensor = $device->sensors()->sole();
        $device->sensors()->update(['sensor_limit_low' => 0.131, 'sensor_limit_low_warn' => 0.131, 'sensor_custom' => 'Reset']);
        $os->getDevice()->unsetRelation('sensors');
        new Sensors()->discover($os);

        $sensor->refresh();
        $this->assertNull($sensor->sensor_limit_low);
        $this->assertNull($sensor->sensor_limit_low_warn);
        $this->assertEqualsWithDelta(0.131, $sensor->sensor_limit_warn, 0.0001);
        $this->assertEqualsWithDelta(0.131, $sensor->sensor_limit, 0.0001);
    }

    /**
     * Te1/1/16 of a WS-C4500X-16 reports the same value for every threshold
     */
    private function fakeBiasCurrentSensor(): void
    {
        $values = [
            'CISCO-ENTITY-SENSOR-MIB::entSensorType.1128' => 'amperes',
            'CISCO-ENTITY-SENSOR-MIB::entSensorScale.1128' => 'milli',
            'CISCO-ENTITY-SENSOR-MIB::entSensorPrecision.1128' => '1',
            'CISCO-ENTITY-SENSOR-MIB::entSensorValue.1128' => '61',
            'ENTITY-MIB::entPhysicalName.1128' => 'Te1/1/16 Bias Current',
        ];
        foreach ([['major', 'greaterOrEqual'], ['minor', 'greaterOrEqual'], ['minor', 'lessOrEqual'], ['major', 'lessOrEqual']] as $index => [$severity, $relation]) {
            $values["CISCO-ENTITY-SENSOR-MIB::entSensorThresholdSeverity.1128.$index"] = $severity;
            $values["CISCO-ENTITY-SENSOR-MIB::entSensorThresholdRelation.1128.$index"] = $relation;
            $values["CISCO-ENTITY-SENSOR-MIB::entSensorThresholdValue.1128.$index"] = '1310';
        }

        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('walk')->willReturnCallback(fn (string $target, string $oid): SnmpResponse => new SnmpResponse(
            array_filter($values, fn (string $key): bool => str_starts_with($key, "$oid."), ARRAY_FILTER_USE_KEY),
        ));
        $backend->method('get')->willReturn(new SnmpResponse([]));
        $this->app->instance(SnmpBackendInterface::class, $backend);
    }
}
