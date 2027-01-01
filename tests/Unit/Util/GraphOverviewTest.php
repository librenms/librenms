<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Util;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Graph;

final class GraphOverviewTest extends TestCase
{
    public function testFlatListOverviewGraphs(): void
    {
        $expected = [
            ['graph' => 'device_bits', 'text' => 'Device Traffic'],
            ['graph' => 'device_processor', 'text' => 'CPU Usage'],
        ];
        LibrenmsConfig::set('os.test-flat.over', $expected);

        $device = $this->makeSnmpDevice('test-flat', 'network');

        $this->assertSame($expected, Graph::getOverviewGraphsForDevice($device));
    }

    public function testTypeKeyedOverviewGraphsMatchesDeviceTypeAndFallsBackToDefault(): void
    {
        $powerGraphs = [
            ['graph' => 'device_power', 'text' => 'Power'],
        ];
        $envGraphs = [
            ['graph' => 'device_temperature', 'text' => 'Temperature'],
            ['graph' => 'device_humidity', 'text' => 'Humidity'],
        ];

        LibrenmsConfig::set('os.test-typed.over', [
            'default' => $powerGraphs,
            'environment' => $envGraphs,
        ]);

        $this->assertSame($envGraphs, Graph::getOverviewGraphsForDevice($this->makeSnmpDevice('test-typed', 'environment')));
        $this->assertSame($powerGraphs, Graph::getOverviewGraphsForDevice($this->makeSnmpDevice('test-typed', 'power')));
    }

    public function testTypeKeyedOverviewGraphsWithoutMatchOrDefaultFallsBackToGlobalDefault(): void
    {
        LibrenmsConfig::set('os.test-partial.over', [
            'environment' => [
                ['graph' => 'device_temperature', 'text' => 'Temperature'],
            ],
        ]);

        $device = $this->makeSnmpDevice('test-partial', 'power');

        $this->assertSame(LibrenmsConfig::get('os.default.over'), Graph::getOverviewGraphsForDevice($device));
    }

    private function makeSnmpDevice(string $os, string $type): Device
    {
        $device = new Device(['os' => $os, 'type' => $type, 'hostname' => 'test-device']);
        $device->setRelation('pollingMethods', collect([
            new DevicePollingMethod(['method_type' => PollingMethodType::Snmp, 'enabled' => true]),
        ]));

        return $device;
    }
}
