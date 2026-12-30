<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\OS;
use LibreNMS\OS\Brother;
use LibreNMS\Tests\InMemoryDbTestCase;

final class BrotherTest extends InMemoryDbTestCase
{
    public function testRenamedPrinterKeepsItsModelAndFullFirmwareVersion(): void
    {
        // MFC-L3750CDW with a user edited mDNS name
        $this->mock(SnmpBackendInterface::class)->allows('get')->andReturn(new SnmpResponse([
            'BROTHER-MIB::brmDNSPrinterName.0' => 'Brother',
            'BROTHER-MIB::brieee1284id.0' => 'MFG:Brother;CMD:PJL,PCL,PCLXL,URF;MDL:MFC-L3750CDW series;CLS:PRINTER;',
            'BROTHER-MIB::brpsFirmwareDescription.0' => 'Firmware Ver.Z ',
            'BROTHER-MIB::brInfoDeviceRomVersion.0' => 'ZJ2606120536',
        ]));

        $device = Device::factory()->create(['os' => 'brother']);
        DevicePollingMethod::factory()->create(['device_id' => $device->device_id]);
        DeviceCache::setPrimary($device->device_id);

        $deviceArray = $device->toArray();
        $os = OS::make($deviceArray);
        $this->assertInstanceOf(Brother::class, $os);
        $os->discoverOS($device);

        $this->assertSame('MFC-L3750CDW', $device->hardware);
        $this->assertSame('ZJ', $device->version);
    }
}
