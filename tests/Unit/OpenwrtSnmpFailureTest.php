<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\Sensors\WirelessClientsDiscovery;
use LibreNMS\OS;
use LibreNMS\Tests\TestCase;
use Mockery;

final class OpenwrtSnmpFailureTest extends TestCase
{
    public function testWirelessWalkConnectionFailureDoesNotReturnAnEmptyInventory(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('cache')->andReturnSelf();
        $query->shouldReceive('walk')
            ->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $device = ['os' => 'openwrt'];
        $os = OS::make($device);
        $this->assertInstanceOf(WirelessClientsDiscovery::class, $os);
        $this->expectException(SnmpConnectionException::class);
        $os->discoverWirelessClients();
    }

    public function testEmptyWirelessTableStillReturnsNoSensors(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('cache')->andReturnSelf();
        $query->shouldReceive('walk')->andReturn(new SnmpResponse);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $device = ['os' => 'openwrt'];
        $os = OS::make($device);
        $this->assertInstanceOf(WirelessClientsDiscovery::class, $os);
        $this->assertSame([], $os->discoverWirelessClients());
    }
}
