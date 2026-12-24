<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Discovery;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Discovery\SensorYamlDiscoveryDefinition;
use LibreNMS\Enum\SensorType;
use LibreNMS\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

final class SensorYamlDiscoveryTest extends TestCase
{
    public function testSensorTypeReplacesTheOsName(): void
    {
        $sensors = $this->discover(SensorType::Current, [
            ['oid' => 'TEST-MIB::current', 'value' => 'TEST-MIB::current', 'num_oid' => '.1.2.{{ $index }}', 'descr' => 'Legacy', 'sensor_type' => 'legacy'],
            ['oid' => 'TEST-MIB::current', 'value' => 'TEST-MIB::current', 'num_oid' => '.1.3.{{ $index }}', 'index' => 'b{{ $index }}', 'descr' => 'Yaml'],
        ], ['TEST-MIB::current' => [1 => ['TEST-MIB::current' => 5]]]);

        $this->assertSame(['Legacy' => 'legacy', 'Yaml' => 'test-os'], $sensors->pluck('sensor_type', 'sensor_descr')->all());
    }

    public function testUnavailableLimitsAreNotUsed(): void
    {
        $sensor = $this->discover(SensorType::Temperature, [[
            'oid' => 'TEST-MIB::temp',
            'num_oid' => '.1.2.3.{{ $index }}',
            'descr' => 'Temp',
            'divisor' => 100,
            'warn_limit' => 'TEST-MIB::warn',
            'high_limit' => 'TEST-MIB::high',
            'skip_limit_values' => [-100001],
        ]], [
            'TEST-MIB::temp' => [1 => ['TEST-MIB::temp' => 3000]],
            'TEST-MIB::warn' => [1 => ['TEST-MIB::warn' => '6000']],
            'TEST-MIB::high' => [1 => ['TEST-MIB::high' => '-100001']],
        ])->sole();

        $this->assertEquals(60, $sensor->sensor_limit_warn);
        $this->assertFalse($sensor->getAttribute('sensor_limit'));
        $this->assertNull($sensor->sensor_limit_low);
    }

    public function testApcUpsPhaseSensorsOfAThreePhaseUps(): void
    {
        $walked = [
            'PowerNet-MIB::upsPhaseNumInputPhases' => [1 => ['PowerNet-MIB::upsPhaseNumInputPhases' => 3]],
            'PowerNet-MIB::upsPhaseOutputPercentLoad' => ['1.1.1' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 40], '1.1.2' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 41], '1.1.3' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => -1]],
            'PowerNet-MIB::upsPhaseOutputCurrent' => ['1.1.1' => ['PowerNet-MIB::upsPhaseOutputCurrent' => 125], '1.1.3' => ['PowerNet-MIB::upsPhaseOutputCurrent' => 127]],
            'PowerNet-MIB::upsPhaseInputVoltage' => ['1.1.1' => ['PowerNet-MIB::upsPhaseInputVoltage' => 230], '1.1.2' => ['PowerNet-MIB::upsPhaseInputVoltage' => 229], '2.1.2' => ['PowerNet-MIB::upsPhaseInputVoltage' => 231], '3.1.1' => ['PowerNet-MIB::upsPhaseInputVoltage' => 232]],
            'PowerNet-MIB::upsHighPrecOutputCurrent' => [0 => ['PowerNet-MIB::upsHighPrecOutputCurrent' => 50]],
        ];

        $this->assertSame([
            'load 1.1.1 Phase 1' => 40,
            'load 1.1.2 Phase 2' => 41,
            'voltage 3.1.3.1.1.1 Phase 1 Input' => 230,
            'voltage 3.1.3.1.1.2 Phase 2 Input' => 229,
            'voltage 3.1.3.2.1.2 Phase 2 Bypass Input' => 231,
            'current 1.1.1 Phase 1 Output' => 12.5,
            'current 1.1.3 Phase 3 Output' => 12.7,
        ], $this->discoverApc($walked, [SensorType::Load, SensorType::Voltage, SensorType::Current]));
    }

    public function testApcUpsPhaseSensorsOfASinglePhaseUps(): void
    {
        $walked = [
            'PowerNet-MIB::upsPhaseOutputPercentLoad' => ['1.1' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 40]],
            'PowerNet-MIB::upsHighPrecOutputCurrent' => [0 => ['PowerNet-MIB::upsHighPrecOutputCurrent' => 50]],
        ];

        $this->assertSame(['current 0 Phase 0 Output' => 5], $this->discoverApc($walked, [SensorType::Load, SensorType::Voltage, SensorType::Current]));
    }

    public function testApcInRowChillerTemperatures(): void
    {
        $walked = [
            'PowerNet-MIB::airIRRCGroupSetpointsCoolMetric' => [0 => ['PowerNet-MIB::airIRRCGroupSetpointsCoolMetric' => 240]],
            'PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric' => [0 => ['PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric' => 221]],
            'PowerNet-MIB::airIRRCUnitStatusLeavingFluidTemperatureMetric' => [0 => ['PowerNet-MIB::airIRRCUnitStatusLeavingFluidTemperatureMetric' => 135]],
        ];

        $this->assertSame([
            'temperature Ra 0 Rack Inlet' => 22.1,
            'temperature Le 0 Leaving Fluid' => 13.5,
        ], $this->discoverApc($walked, [SensorType::Temperature]));
    }

    public function testApcInRowChillerTemperaturesNeedTheCoolSetpoint(): void
    {
        $walked = [
            'PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric' => [0 => ['PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric' => 221]],
        ];

        $this->assertSame([], $this->discoverApc($walked, [SensorType::Temperature]));
    }

    /**
     * Discover the apc.yaml items that set a legacy sensor_type
     *
     * @param  array<string, array<int|string, array<string, mixed>>>  $walked
     * @param  list<SensorType>  $types
     * @return array<string, int|float>
     */
    private function discoverApc(array $walked, array $types): array
    {
        $yaml = Yaml::parseFile(resource_path('definitions/os_discovery/apc.yaml'))['modules']['sensors'];
        $result = [];

        foreach ($types as $type) {
            $items = array_values(array_filter($yaml[$type->value]['data'], fn (array $item): bool => isset($item['sensor_type'])));
            foreach ($this->discover($type, $items, $walked) as $sensor) {
                $key = $sensor->sensor_type === 'apcUPS' ? '' : "$sensor->sensor_type ";
                $result["$sensor->sensor_class $key$sensor->sensor_index $sensor->sensor_descr"] = $sensor->sensor_current;
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<int|string, array<string, mixed>>>  $walked
     * @return Collection<int, Sensor>
     */
    private function discover(SensorType $type, array $items, array $walked): Collection
    {
        $items = array_map(fn (array $item): array => $item + ['value' => $item['oid']], $items);

        return new SensorYamlDiscoveryDefinition($type)->discover(['data' => $items], [
            'poller_type' => 'snmp',
            'sensor_class' => $type->value,
            'sensor_type' => 'test-os',
        ], $walked);
    }
}
