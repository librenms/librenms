<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Discovery;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;

final class EquallogicSensorsTest extends InMemoryDbTestCase
{
    public function testExistingSensorKeepsItsIndexWhenAMemberIsAdded(): void
    {
        $device = Device::factory()->create(['os' => 'equallogic']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);
        Sensor::factory()->for($device)->create([
            'sensor_class' => 'fanspeed',
            'sensor_type' => 'snmp',
            'sensor_index' => '101',
            'sensor_oid' => '.1.3.6.1.4.1.12740.2.1.7.1.3.1.1137052227.1',
        ]);

        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('walk')->willReturnCallback(fn (string $target, string $oid): SnmpResponse => new SnmpResponse($oid === 'EQLMEMBER-MIB::eqlMemberHealthDetailsFanTable' ? [
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanName[1][645498532][1]' => 'Power Cooling Module 0 Fan 0',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanName[1][1137052227][1]' => 'Power Cooling Module 0 Fan 0',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanValue[1][645498532][1]' => '5130',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanValue[1][1137052227][1]' => '5200',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanCurrentState[1][645498532][1]' => '1',
            'EQLMEMBER-MIB::eqlMemberHealthDetailsFanCurrentState[1][1137052227][1]' => '1',
        ] : []));
        $this->app->instance(SnmpBackendInterface::class, $backend);

        $deviceArray = $device->toArray();
        $sensors = OS::make($deviceArray)->discoverSensors([SensorType::Fanspeed]);

        $this->assertEquals(['645498532.1' => 5130, '101' => 5200], $sensors->pluck('sensor_current', 'sensor_index')->all());
    }
}
