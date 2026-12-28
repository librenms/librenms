<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Discovery;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;

final class VrpOpticalSensorsTest extends InMemoryDbTestCase
{
    public function testWarnThresholdsTheTransceiverDoesNotHaveAreNotLimits(): void
    {
        $sensors = $this->discover([
            'BiasCurrent' => 5232, 'LaneRxPower' => '-148.00',
            'RxLowThreshold' => -1410, 'RxHighThreshold' => 200, 'RxLowWarnThreshold' => -5000, 'RxHighWarnThreshold' => -5000,
        ]);

        $rx = $sensors['rx-7'];
        $this->assertEquals([-1.48, -14.1, null, null, 2], [$rx->sensor_current, $rx->sensor_limit_low, $rx->sensor_limit_low_warn, $rx->sensor_limit_warn, $rx->sensor_limit]);
    }

    public function testATransceiverWithoutDiagnosticsHasNoSensors(): void
    {
        $this->assertSame([], $this->discover(['BiasCurrent' => 2147483647, 'RxPower' => 0, 'TxPower' => 0, 'LaneRxPower' => '', 'LaneTxPower' => '']));
    }

    public function testAnInactiveLaserOnlyHasSensorsWhenThePortIsNotShutDown(): void
    {
        $laserOff = ['BiasCurrent' => 0, 'RxPower' => 0, 'TxPower' => 0, 'LaneRxPower' => '-4000.00', 'LaneTxPower' => '-4000.00'];

        $this->assertSame([], $this->discover($laserOff, 'down'));
        $this->assertEquals(['rx-7' => -40, 'tx-7' => -40], array_map(fn (Sensor $sensor) => $sensor->sensor_current, $this->discover($laserOff, 'up')));
    }

    /**
     * @param  array<string, int|string>  $optical  hwOpticalModuleInfoTable columns without their hwEntityOptical prefix
     * @return array<string, Sensor>
     */
    private function discover(array $optical, string $ifAdminStatus = 'up'): array
    {
        $device = Device::factory()->create(['os' => 'vrp']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        Port::factory()->for($device)->create(['ifIndex' => 3, 'ifAdminStatus' => $ifAdminStatus]);
        DeviceCache::setPrimary($device->device_id);

        $table = '';
        foreach (['Voltage' => 3299] + $optical as $column => $value) {
            $table .= "HUAWEI-ENTITY-EXTENT-MIB::hwEntityOptical{$column}[7] = $value\n";
        }

        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('walk')->willReturnCallback(fn (string $target, string $oid): RawSnmpResponse => new RawSnmpResponse(match ($oid) {
            'HUAWEI-ENTITY-EXTENT-MIB::hwOpticalModuleInfoTable' => $table,
            'ENTITY-MIB::entAliasMappingIdentifier' => 'ENTITY-MIB::entAliasMappingIdentifier[7][0] = IF-MIB::ifIndex.3',
            default => '',
        }));
        $this->app->instance(SnmpBackendInterface::class, $backend);

        $deviceArray = $device->toArray();

        return OS::make($deviceArray)->discoverSensors([SensorType::Dbm])->keyBy('sensor_index')->all();
    }
}
