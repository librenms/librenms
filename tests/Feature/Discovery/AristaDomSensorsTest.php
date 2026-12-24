<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Discovery;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Port;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;

final class AristaDomSensorsTest extends InMemoryDbTestCase
{
    public function testLaneSensorsAreLinkedToThePortWithoutBreakout(): void
    {
        $device = Device::factory()->create(['os' => 'arista_eos']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);
        foreach (['Ethernet1/1' => 1001, 'Ethernet3/1' => 3001, 'Ethernet3/2' => 3002, 'Ethernet25/1' => 25001, 'Ethernet25/3' => 25003] as $ifName => $ifIndex) {
            Port::factory()->for($device)->create(['ifName' => $ifName, 'ifIndex' => $ifIndex]);
        }

        $names = [
            100301211 => 'DOM TX Bias Sensor for Ethernet1/1',
            100301221 => 'DOM TX Bias Sensor for Ethernet1/2',
            100301241 => 'DOM TX Bias Sensor for Ethernet1/4',
            100303221 => 'DOM TX Bias Sensor for Ethernet3/2',
            100325221 => 'DOM TX Bias Sensor for Ethernet25/2',
        ];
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
        $sensors = OS::make($deviceArray)->discoverEntitySensors();

        $this->assertSame([
            '100301211' => ['1001', 'transceiver'],
            '100301221' => ['1001', 'transceiver'],
            '100301241' => ['1001', 'transceiver'],
            '100303221' => ['3002', 'transceiver'],
            '100325221' => ['100325221', 'SFPs'],
        ], $sensors->mapWithKeys(fn (Sensor $sensor): array => [$sensor->sensor_index => [(string) $sensor->entPhysicalIndex, $sensor->group]])->all());
    }
}
