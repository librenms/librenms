<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class LiebertTest extends InMemoryDbTestCase
{
    /**
     * @param  array<string, string>  $environmental  LIEBERT-GP-ENVIRONMENTAL-MIB values
     * @param  list<string>  $expected
     */
    #[DataProvider('environmentalValues')]
    public function testFlexibleSensorsFillInWhatTheEnvironmentalMibDoesNotMeasure(array $environmental, array $expected): void
    {
        (new Sensors)->discover($this->coolingUnit($environmental));

        $flexible = Sensor::where('sensor_oid', 'like', '.1.3.6.1.4.1.476.1.42.3.9.30.%')->orderBy('sensor_class')->pluck('sensor_class')->all();
        $this->assertSame($expected, $flexible);
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function environmentalValues(): array
    {
        return [
            'no environmental mib' => [[], ['humidity', 'percent', 'pressure', 'temperature']],
            'capacity not available' => [['lgpEnvStateCoolingCapacity.0' => '4294967295'], ['humidity', 'percent', 'pressure', 'temperature']],
            'one of the capacities available' => [
                ['lgpEnvStateCoolingCapacity.0' => '4294967295', 'lgpEnvStateFanCapacity.0' => '60'],
                ['humidity', 'pressure', 'temperature'],
            ],
            'temperature' => [['lgpEnvReturnAirTemperature.0' => '22'], ['humidity', 'percent', 'pressure']],
            'humidity' => [['lgpEnvReturnAirHumidity.0' => '45'], ['percent', 'pressure', 'temperature']],
        ];
    }

    /**
     * @param  array<string, string>  $environmental
     */
    private function coolingUnit(array $environmental): OS
    {
        $device = Device::factory()->create(['os' => 'liebert', 'sysObjectID' => '.1.3.6.1.4.1.476.1.42']);
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => false,
        ]);

        $values = [];
        foreach ($environmental as $oid => $value) {
            $values["LIEBERT-GP-ENVIRONMENTAL-MIB::$oid"] = $value;
        }
        foreach ([4125, 4132, 4124, 4141] as $row => $unit) {
            $values["LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryDataLabel.1.2.1.$row.1"] = "Reading $row";
            $values["LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryIntegerValue.1.2.1.$row.1"] = '20';
            $values["LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryAccessibility.1.2.1.$row.1"] = '1';
            $values["LIEBERT-GP-FLEXIBLE-MIB::lgpFlexibleEntryUnitsOfMeasureEnum.1.2.1.$row.1"] = (string) $unit;
        }

        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturn(new RawSnmpResponse('.1.3.6.1.4.1.476.1.42.2.4.2.1.4.1 = .1.3.6.1.4.1.476.1.42.4.3.1', '', 0));
        $backend->shouldReceive('next')->andReturn(new RawSnmpResponse('', '', 0));
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid) use ($values): RawSnmpResponse {
            $lines = [];
            foreach ($values as $name => $value) {
                if (str_starts_with($name, "$oid.")) {
                    $lines[] = "$name = $value";
                }
            }

            return new RawSnmpResponse(implode("\n", $lines), '', 0);
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));

        DeviceCache::setPrimary($device->device_id);

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }
}
