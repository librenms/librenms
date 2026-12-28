<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Cache\Port as PortCache;
use LibreNMS\Tests\DBTestCase;

final class PortCacheTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testNameLookupsDoNotShareTheirCache(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create(['ifIndex' => 7, 'ifName' => 'eth7']);

        $cache = new PortCache;
        $this->assertSame('eth7', $cache->getNameFromIfIndex(7, $device));
        $this->assertSame($port->port_id, $cache->getIdFromIfName('eth7', $device));

        $cache = new PortCache;
        $this->assertSame($port->port_id, $cache->getIdFromIfName('eth7', $device));
        $this->assertSame('eth7', $cache->getNameFromIfIndex(7, $device));
    }

    public function testPortsSharingAnIfNameKeepTheirNames(): void
    {
        $device = Device::factory()->create();
        Port::factory()->for($device)->create(['ifIndex' => 1, 'ifName' => 'Gi0/1', 'deleted' => 1]);
        $current = Port::factory()->for($device)->create(['ifIndex' => 2, 'ifName' => 'Gi0/1']);

        $cache = new PortCache;
        $this->assertSame('Gi0/1', $cache->getNameFromIfIndex(1, $device));
        $this->assertSame('Gi0/1', $cache->getNameFromIfIndex(2, $device));
        $this->assertSame($current->port_id, $cache->getIdFromIfName('Gi0/1', $device));
    }

    public function testDeletedPortsAreNotFoundByIfName(): void
    {
        $device = Device::factory()->create();
        $live = Port::factory()->for($device)->create(['ifIndex' => 1, 'ifName' => 'Ethernet25/1']);
        Port::factory()->for($device)->create(['ifIndex' => 2, 'ifName' => 'Ethernet25/1', 'deleted' => 1]);
        Port::factory()->for($device)->create(['ifIndex' => 3, 'ifName' => 'Ethernet25/2', 'deleted' => 1]);

        $cache = new PortCache;
        $this->assertSame($live->port_id, $cache->getIdFromIfName('Ethernet25/1', $device));
        $this->assertNull($cache->getByIfName('Ethernet25/2', $device));
    }

    public function testIndexAndNameLookupsShareOneQuery(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create(['ifIndex' => 3, 'ifName' => 'eth3']);

        $cache = new PortCache;
        DB::enableQueryLog();
        $this->assertSame($port->port_id, $cache->getIdFromIfIndex('3', $device));
        $this->assertSame($port->port_id, $cache->getIdFromIfName('eth3', $device->device_id));
        $this->assertSame('eth3', $cache->getNameFromIfIndex(3, $device));
        $this->assertNull($cache->getIdFromIfIndex(4, $device));
        $this->assertNull($cache->getNameFromIfIndex(4, $device));

        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }
}
