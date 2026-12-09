<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Sensor;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Tests\InMemoryDbTestCase;
use Mockery;

final class DracTest extends InMemoryDbTestCase
{
    /** @var list<string> */
    private array $walked = [];

    public function testARackIdracGetsItsSensorsWhenTheChassisStatusWalksTimeOut(): void
    {
        $os = $this->drac('iDRAC9');

        (new Sensors)->discover($os);

        $this->assertSame(['drsGlobalSystemStatus.0'], Sensor::where('device_id', $os->getDeviceId())->pluck('sensor_index')->all());
        $this->assertSame([], $this->chassisStatusWalks());
    }

    public function testACmcWalksTheChassisStatus(): void
    {
        $os = $this->drac('PowerEdge M1000e');

        (new Sensors)->discover($os);

        $this->assertContains('DELL-RAC-MIB::drsCMCCurrStatus', $this->walked);
        $this->assertCount(8, $this->chassisStatusWalks());
    }

    public function testTheChassisStatusIsWalkedWhenTheDeviceDoesNotSayWhatItIs(): void
    {
        $os = $this->drac(null);

        (new Sensors)->discover($os);

        $this->assertContains('DELL-RAC-MIB::drsIOMCurrStatus', $this->walked);
    }

    /**
     * @return list<string>
     */
    private function chassisStatusWalks(): array
    {
        return array_values(array_filter($this->walked, fn (string $oid): bool => (bool) preg_match('/^DELL-RAC-MIB::drs[A-Za-z]+CurrStatus$/', $oid)));
    }

    /**
     * @param  ?string  $productShortName  DELL-RAC-MIB::drsProductShortName.0, null when the device does not answer it
     */
    private function drac(?string $productShortName): OS
    {
        $device = Device::factory()->create(['os' => 'drac', 'sysObjectID' => '.1.3.6.1.4.1.674.10892.5']);
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => false,
        ]);

        $timeout = new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1);
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturnUsing(function (string $target, array $oids) use ($productShortName, $timeout): RawSnmpResponse {
            if (in_array('DELL-RAC-MIB::drsProductShortName.0', $oids)) {
                return $productShortName === null ? $timeout : new RawSnmpResponse("DELL-RAC-MIB::drsProductShortName.0 = $productShortName", '', 0);
            }

            return new RawSnmpResponse('SNMPv2-MIB::sysObjectID.0 = .1.3.6.1.4.1.674.10892.5', '', 0);
        });
        // a rack iDRAC does not answer the chassis status in time
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid) use ($productShortName, $timeout): RawSnmpResponse {
            $this->walked[] = $oid;

            return match (true) {
                $oid === 'IDRAC-MIB-SMIv2::globalSystemStatus' => new RawSnmpResponse('IDRAC-MIB-SMIv2::globalSystemStatus.0 = 3', '', 0),
                str_ends_with($oid, 'CurrStatus') && $productShortName !== 'PowerEdge M1000e' => $timeout,
                default => new RawSnmpResponse('', '', 0),
            };
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));

        DeviceCache::setPrimary($device->device_id);

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }
}
