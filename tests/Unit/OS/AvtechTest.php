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

final class AvtechTest extends InMemoryDbTestCase
{
    public function testRoomAlert32eSensorsAreKeptWhenTheirWalkTimesOut(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916.1.8', timeouts: ['.1.3.6.1.4.1.20916.1.8.1']);
        Sensor::factory()->create([
            'device_id' => $os->getDeviceId(),
            'poller_type' => 'snmp',
            'sensor_class' => 'voltage',
            'sensor_oid' => '.1.3.6.1.4.1.20916.1.8.1.1.5.1.0',
        ]);

        (new Sensors)->discover($os);

        $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
    }

    public function testSensorsAreKeptWhenTheDeviceDoesNotSayWhichProductItIs(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916', timeouts: ['.1.3.6.1.4.1.20916.1']);
        Sensor::factory()->create([
            'device_id' => $os->getDeviceId(),
            'poller_type' => 'snmp',
            'sensor_class' => 'temperature',
            'sensor_oid' => '.1.3.6.1.4.1.20916.1.11.1.1.1.2.0',
        ]);

        (new Sensors)->discover($os);

        $this->assertSame(1, Sensor::where('device_id', $os->getDeviceId())->count());
    }

    private static function timeout(): RawSnmpResponse
    {
        return new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1);
    }

    /**
     * @param  list<string>  $timeouts  walked oids that time out
     */
    private function avtech(string $sysObjectId, array $timeouts): OS
    {
        $device = Device::factory()->create(['os' => 'avtech', 'sysObjectID' => $sysObjectId]);
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'method_type' => PollingMethodType::Snmp,
            'affects_availability' => false,
        ]);

        $timeout = self::timeout();
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->andReturn(new RawSnmpResponse('SNMPv2-MIB::sysObjectID.0 = .1.3.6.1.4.1.20916', '', 0));
        $backend->shouldReceive('next')->andReturn($timeout);
        $backend->shouldReceive('walk')->andReturnUsing(fn (string $target, string $oid): RawSnmpResponse => in_array($oid, $timeouts) ? $timeout : new RawSnmpResponse('', '', 0));
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));

        DeviceCache::setPrimary($device->device_id);

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }
}
