<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Discovery;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SensorType;
use LibreNMS\OS;
use LibreNMS\Tests\InMemoryDbTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class BdcomOnuSensorsTest extends InMemoryDbTestCase
{
    #[TestWith(['"4A 6F 73 C3 A9 "', 'José'], 'non-ASCII, net-snmp prints hex')]
    #[TestWith(['"Customer0001"', 'Customer0001'], 'ASCII')]
    #[TestWith(['"12"', '12'], 'looks like hex')]
    #[TestWith(['"99"', '99'], 'looks like a non-ASCII byte')]
    #[TestWith(['"AB 12"', 'AB 12'], 'looks like multiple hex bytes')]
    public function testOnuNameInDescription(string $snmpValue, string $name): void
    {
        $device = Device::factory()->create(['os' => 'bdcom']);
        DevicePollingMethod::factory()->for($device)->create(['method_type' => PollingMethodType::Snmp]);
        DeviceCache::setPrimary($device->device_id);

        $backend = $this->createStub(SnmpBackendInterface::class);
        $backend->method('walk')->willReturnCallback(function (string $target, string $oid) use ($snmpValue): RawSnmpResponse {
            $values = [
                'NMS-EPON-ONU::opModuleRxPower' => 'NMS-EPON-ONU::opModuleRxPower[26] = -215',
                'NMS-EPON-ONU::onuID' => 'NMS-EPON-ONU::onuID[26] = "00 00 5E 00 53 01 "',
                'NMS-EPON-LLID-ONU-BIND::llidOnuBindDesc' => "NMS-EPON-LLID-ONU-BIND::llidOnuBindDesc[10][0.0.94.0.83.1] = $snmpValue",
            ];

            return new RawSnmpResponse($values[$oid] ?? '');
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);

        $deviceArray = $device->toArray();
        $sensors = OS::make($deviceArray)->discoverSensors([SensorType::Dbm]);

        $this->assertSame("ifIndex 26 ONU RX - $name", $sensors->sole()->sensor_descr);
    }
}
