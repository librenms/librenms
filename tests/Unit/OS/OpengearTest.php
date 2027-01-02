<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use App\Facades\DeviceCache;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Enum\WirelessSensorType;
use LibreNMS\OS\Opengear;
use LibreNMS\Tests\TestCase;
use LibreNMS\Tests\Traits\FakesSnmpBackend;

final class OpengearTest extends TestCase
{
    use FakesSnmpBackend;

    public function testDiscoversCellularRssiAndSignalQualityWirelessSensors(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('walk')
            ->once()
            ->andReturn(new SnmpResponse([
                'OG-OMTELEM-MIB::ogOmCellUimPhysicalSlot.1' => '1',
                'OG-OMTELEM-MIB::ogOmCellUimSignalQuality.1' => '63',
                'OG-OMTELEM-MIB::ogOmCellUimRssi.1' => '-74',
                'OG-OMTELEM-MIB::ogOmCellUimPhysicalSlot.2' => '2',
                'OG-OMTELEM-MIB::ogOmCellUimSignalQuality.2' => '0',
                'OG-OMTELEM-MIB::ogOmCellUimRssi.2' => '0',
            ]));

        $device = DeviceCache::getPrimary();
        $device->os = 'opengear';
        $deviceArray = $device->toArray();
        /** @var Opengear $os */
        $os = Opengear::make($deviceArray);

        $rssiSensors = $os->discoverWirelessRssi();
        $this->assertCount(1, $rssiSensors);
        $rssi = $rssiSensors[0]->toModel();
        $this->assertSame(WirelessSensorType::Rssi, $rssi->sensor_class);
        $this->assertSame(['.1.3.6.1.4.1.25049.10.19.6.1.1.10.1'], $rssi->sensor_oids);
        $this->assertSame('ogOmCellUimRssi.1', $rssi->sensor_index);
        $this->assertSame('Cellular Slot 1 RSSI', $rssi->sensor_descr);
        $this->assertSame(-74, $rssi->sensor_current);

        $qualitySensors = $os->discoverWirelessQuality();
        $this->assertCount(1, $qualitySensors);
        $quality = $qualitySensors[0]->toModel();
        $this->assertSame(WirelessSensorType::Quality, $quality->sensor_class);
        $this->assertSame(['.1.3.6.1.4.1.25049.10.19.6.1.1.9.1'], $quality->sensor_oids);
        $this->assertSame('ogOmCellUimSignalQuality.1', $quality->sensor_index);
        $this->assertSame('Cellular Slot 1 Signal Quality', $quality->sensor_descr);
        $this->assertSame(63, $quality->sensor_current);
    }
}
