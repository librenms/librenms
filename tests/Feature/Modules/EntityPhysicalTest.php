<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use App\Models\Device;
use App\Models\EntPhysical;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Modules\EntityPhysical;
use LibreNMS\OS;
use LibreNMS\Tests\DBTestCase;
use Mockery;

final class EntityPhysicalTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testInventoryIsKeptWhenTheWalkTimesOut(): void
    {
        $partialWalk = new SnmpResponse(['ENTITY-MIB::entPhysicalDescr[1]' => 'Chassis'], 'Timeout: No Response from udp:192.0.2.1:161', 1);

        $this->assertSame([1, 2], $this->discover($partialWalk));
    }

    public function testInventoryIsRemovedWhenTheDeviceHasNone(): void
    {
        $this->assertSame([], $this->discover(new SnmpResponse([])));
    }

    /**
     * Discover a device that has entities 1 and 2
     *
     * @return int[] the entities it has afterwards
     */
    private function discover(SnmpResponse $response): array
    {
        $device = Device::factory()->create(['os' => 'generic']);
        EntPhysical::factory()->for($device)->create(['entPhysicalIndex' => 1]);
        EntPhysical::factory()->for($device)->create(['entPhysicalIndex' => 2]);
        DeviceCache::setPrimary($device->device_id);
        $deviceArray = DeviceCache::refresh($device->device_id)->toArray();

        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('cache', 'hideMib', 'enumStrings')->andReturnSelf();
        $query->shouldReceive('walk')->andReturn($response);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        (new EntityPhysical)->discover(OS::make($deviceArray));

        return $device->entityPhysical()->orderBy('entPhysicalIndex')->pluck('entPhysicalIndex')->all();
    }
}
