<?php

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
    /** @var list<string> */
    private array $walked = [];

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

    public function testTheProductOfTheSysObjectIdIsWalked(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916.1.10');

        (new Sensors)->discover($os);

        $this->assertContains('ROOMALERT12E-MIB::internal-sen-1', $this->walked);
        $this->assertSame([], $this->otherProducts('ROOMALERT12E-MIB::'));
    }

    public function testTheFirstProductOidGivesTheProductOfTheSModels(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916', '.1.3.6.1.4.1.20916.1.12.1.1.1.2.0 = 2500');

        (new Sensors)->discover($os);

        $this->assertContains('ROOMALERT12S-MIB::internal-tempc', $this->walked);
        $this->assertContains('ROOMALERT12S-MIB::labels-internal-sen1', $this->walked);
        $this->assertSame([], $this->otherProducts('ROOMALERT12S-MIB::'));
    }

    public function testNoProductIsWalkedWhenTheDeviceHasNone(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916', '');

        (new Sensors)->discover($os);

        $this->assertSame([], $this->otherProducts(null));
    }

    public function testEveryProductIsWalkedWhenTheDeviceDoesNotSayWhichItIs(): void
    {
        $os = $this->avtech('.1.3.6.1.4.1.20916', self::timeout());

        (new Sensors)->discover($os);

        $this->assertContains('ROOMALERT12S-MIB::internal-tempc', $this->walked);
        $this->assertContains('TEMPAGER-MIB::tempreading1c', $this->walked);
        $this->assertContains('.1.3.6.1.4.1.20916.1.8.1', $this->walked);
        $this->assertContains('ROOMALERT-MAX-BASE-STATION-MIB::channelGroupReference', $this->walked);
    }

    private static function timeout(): RawSnmpResponse
    {
        return new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1);
    }

    /**
     * The walked avtech oids that are not of the given mib, every one when it is null
     *
     * @return list<string>
     */
    private function otherProducts(?string $mib): array
    {
        return array_values(array_filter($this->walked, fn (string $oid) => (str_contains($oid, 'ROOMALERT') || str_contains($oid, 'TEMPAGER') || str_starts_with($oid, '.1.3.6.1.4.1.20916.'))
            && ($mib === null || ! str_starts_with($oid, $mib))));
    }

    /**
     * An avtech device, $next is the answer to the getnext of the products subtree, which must not be sent when it is null.
     * The walks of the $timeouts oids time out, the others answer nothing.
     *
     * @param  list<string>  $timeouts
     */
    private function avtech(string $sysObjectId, RawSnmpResponse|string|null $next = null, array $timeouts = []): OS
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
        if ($next === null) {
            $backend->shouldNotReceive('next');
        } else {
            $backend->shouldReceive('next')->andReturn(is_string($next) ? new RawSnmpResponse($next, '', 0) : $next);
        }
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid) use ($timeouts, $timeout): RawSnmpResponse {
            $this->walked[] = $oid;

            return in_array($oid, $timeouts) ? $timeout : new RawSnmpResponse('', '', 0);
        });
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));

        DeviceCache::setPrimary($device->device_id);

        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        return OS::make($deviceArray);
    }
}
