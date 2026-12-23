<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Discovery;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Tests\TestCase;

final class SensorDiscoveryMethodsTest extends TestCase
{
    public function testOnlyMethodsOfTheRequestedClassesRun(): void
    {
        $os = $this->makeOs();
        $os->discoverSensors([SensorType::Temperature]);

        $this->assertSame(['entity', 'mislabeled', 'anything'], $os->called);
    }

    public function testOverrideKeepsTheClassesOfTheOverriddenMethod(): void
    {
        $os = $this->makeOs();
        $os->discoverSensors([SensorType::State]);

        $this->assertSame(['states', 'anything'], $os->called);
    }

    public function testMethodWithoutClassesRunsForAnyClass(): void
    {
        $os = $this->makeOs();
        $os->discoverSensors([SensorType::Airflow]);

        $this->assertSame(['anything'], $os->called);
    }

    public function testClassesMissingFromTheAttributeAreDropped(): void
    {
        Log::shouldReceive('error')->once()->with('discoverMislabeled() returned a voltage sensor, which its DiscoversSensors attribute does not list');
        $os = $this->makeOs();

        $this->assertSame(['temperature-entity', 'dbm-entity', 'temperature-mislabeled', 'humidity-anything'], $this->discovered($os, [SensorType::Temperature, SensorType::Voltage]));
    }

    public function testNothingRunsWithoutClasses(): void
    {
        $os = $this->makeOs();

        $this->assertSame([], $this->discovered($os, []));
        $this->assertSame([], $os->called);
    }

    public function testSensorsAreTaggedWithTheirSource(): void
    {
        $os = $this->makeOs();

        $this->assertSame(['state-states', 'humidity-anything'], $os->discoverSensors([SensorType::State])
            ->map(fn (Sensor $sensor): string => "$sensor->sensor_class-$sensor->sensor_source")->values()->all());
    }

    /**
     * @param  list<SensorType>  $types
     * @return list<string>
     */
    private function discovered(OS $os, array $types): array
    {
        return $os->discoverSensors($types)->map(fn (Sensor $sensor): string => "$sensor->sensor_class-$sensor->sensor_type")->values()->all();
    }

    /**
     * @return OS&object{called: list<string>}
     */
    private function makeOs(): OS
    {
        return new class extends OS
        {
            /** @var list<string> */
            public array $called = [];

            public function __construct()
            {
                $device = ['device_id' => 1, 'os' => 'generic'];
                parent::__construct($device);
            }

            public function discoverEntitySensors(): Collection
            {
                $this->called[] = 'entity';

                return new Collection([new Sensor(['sensor_class' => 'temperature', 'sensor_type' => 'entity', 'sensor_index' => 0]), new Sensor(['sensor_class' => 'dbm', 'sensor_type' => 'entity', 'sensor_index' => 0])]);
            }

            /**
             * @return Collection<int, Sensor>
             */
            #[DiscoversSensors('states', SensorType::State)]
            protected function discoverStates(): Collection
            {
                $this->called[] = 'states';

                return new Collection([new Sensor(['sensor_class' => 'state', 'sensor_type' => 'states', 'sensor_index' => 0])]);
            }

            /**
             * @return Collection<int, Sensor>
             */
            #[DiscoversSensors('mislabeled', SensorType::Temperature)]
            protected function discoverMislabeled(): Collection
            {
                $this->called[] = 'mislabeled';

                return new Collection([new Sensor(['sensor_class' => 'temperature', 'sensor_type' => 'mislabeled', 'sensor_index' => 0]), new Sensor(['sensor_class' => 'voltage', 'sensor_type' => 'mislabeled', 'sensor_index' => 0])]);
            }

            /**
             * @return Collection<int, Sensor>
             */
            #[DiscoversSensors('anything')]
            protected function discoverAnything(): Collection
            {
                $this->called[] = 'anything';

                return new Collection([new Sensor(['sensor_class' => 'humidity', 'sensor_type' => 'anything', 'sensor_index' => 0])]);
            }

            protected function discoverLegacySensors(array $types): Collection
            {
                return new Collection;
            }

            public function discoverUpsMibSensors(): Collection
            {
                return new Collection;
            }

            public function discoverYamlSensors(array $types): Collection
            {
                return new Collection;
            }

            protected function discoverCustomSensors(): Collection
            {
                return new Collection;
            }
        };
    }
}
