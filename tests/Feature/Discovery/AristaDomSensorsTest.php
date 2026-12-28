<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Discovery;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;

final class AristaDomSensorsTest extends InMemoryDbTestCase
{
    public function testLaneSensorsAreLinkedToTheirPort(): void
    {
        $device = Device::factory()->create(['os' => 'arista_eos']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);
        $ports = [
            'Ethernet1/1' => 1001, // 1x 100G
            'Ethernet2/1' => 2001, 'Ethernet2/2' => 2002, 'Ethernet2/3' => 2003, 'Ethernet2/4' => 2004, // 4x 25G
            'Ethernet3/1' => 3001, 'Ethernet3/3' => 3003, 'Ethernet3/5' => 3005, 'Ethernet3/7' => 3007, // 4x 100G with 2 lanes each
            'Ethernet4/48' => 4048, 'Ethernet4/49/1' => 4049, // line card
        ];
        foreach ($ports as $ifName => $ifIndex) {
            Port::factory()->for($device)->create(['ifName' => $ifName, 'ifIndex' => $ifIndex]);
        }

        $sensors = [
            'Ethernet1/1' => ['1001', 'DOM TX Bias  For Ethernet1/1'],
            'Ethernet1/4' => ['1001', 'DOM TX Bias  For Ethernet1/1 lane 4'],
            'Ethernet2/2' => ['2002', 'DOM TX Bias  For Ethernet2/2'],
            'Ethernet3/2' => ['3001', 'DOM TX Bias  For Ethernet3/1 lane 2'],
            'Ethernet3/3' => ['3003', 'DOM TX Bias  For Ethernet3/3'],
            'Ethernet3/8' => ['3007', 'DOM TX Bias  For Ethernet3/7 lane 8'],
            'Ethernet4/48' => ['4048', 'DOM TX Bias  For Ethernet4/48'],
            'Ethernet4/49' => ['4049', 'DOM TX Bias  For Ethernet4/49'],
            'Ethernet4/49/2' => ['4049', 'DOM TX Bias  For Ethernet4/49/1 lane 2'],
        ];
        $lanes = ['Ethernet1' => 4, 'Ethernet2' => 4, 'Ethernet3' => 8, 'Ethernet4/48' => 1, 'Ethernet4/49' => 4];
        $names = [];
        foreach ($lanes as $transceiver => $count) {
            for ($lane = 0; $lane < $count; $lane++) {
                $names[] = "Lane $lane for Xcvr for $transceiver";
                $names[] = "DOM TX Bias Sensor for $transceiver" . ($count > 1 ? '/' . ($lane + 1) : '');
            }
        }
        $names[] = 'DOM TX Bias Sensor for Ethernet4/49';
        $columns = [
            'ENTITY-MIB::entPhysicalDescr' => $names,
            'ENTITY-MIB::entPhysicalName' => $names,
            'ENTITY-SENSOR-MIB::entPhySensorType' => array_fill_keys(array_keys($names), 'amperes'),
            'ENTITY-SENSOR-MIB::entPhySensorScale' => array_fill_keys(array_keys($names), 'milli'),
            'ENTITY-SENSOR-MIB::entPhySensorPrecision' => array_fill_keys(array_keys($names), '2'),
            'ENTITY-SENSOR-MIB::entPhySensorValue' => array_fill_keys(array_keys($names), '4720'),
            'ENTITY-SENSOR-MIB::entPhySensorOperStatus' => array_fill_keys(array_keys($names), 'ok'),
        ];
        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('walk')->willReturnCallback(function (string $target, string $oid) use ($columns): SnmpResponse {
            $values = [];
            foreach ($columns[$oid] ?? [] as $index => $value) {
                $values[explode('::', $oid)[1] . "[$index]"] = $value;
            }

            return new SnmpResponse($values);
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);

        $deviceArray = $device->toArray();
        $discovered = OS::make($deviceArray)->discoverEntitySensors();

        foreach ($sensors as $name => $expected) {
            $sensor = $discovered->firstWhere('sensor_index', array_search("DOM TX Bias Sensor for $name", $names, true));
            $this->assertSame($expected, [$sensor->entPhysicalIndex, $sensor->sensor_descr]);
        }
    }
}
