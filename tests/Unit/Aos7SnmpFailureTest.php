<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Polling\NacPolling;
use LibreNMS\OS;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;

final class Aos7SnmpFailureTest extends TestCase
{
    public function testNacWalkConnectionFailureDoesNotReturnAnEmptyInventory(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numericIndex')->once()->andReturnSelf();
        $query->shouldReceive('walk')->with('ALCATEL-IND1-DA-MIB::alaDaMacVlanUserTable')
            ->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $device = ['os' => 'aos7'];
        $os = OS::make($device);
        $this->assertInstanceOf(NacPolling::class, $os);
        $this->expectException(SnmpConnectionException::class);
        $os->pollNac();
    }

    public function testEmptyNacTableStillReturnsAnEmptyCollection(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('numericIndex')->once()->andReturnSelf();
        $query->shouldReceive('walk')->with('ALCATEL-IND1-DA-MIB::alaDaMacVlanUserTable')->andReturn(new SnmpResponse);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $device = ['os' => 'aos7'];
        $os = OS::make($device);
        $this->assertInstanceOf(NacPolling::class, $os);
        $this->assertCount(0, $os->pollNac());
    }

    public function testTransceiverWalkConnectionFailureDoesNotReturnEmptyInventory(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->with('ALCATEL-IND1-PORT-MIB::ddmPortSupplyVoltage')
            ->andReturn(new SnmpResponse([], 'Timeout: No Response from udp:192.0.2.1:161', 1));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $os = Mockery::mock(OS\Aos7::class)->makePartial();
        $os->shouldNotReceive('getDevice');

        $this->expectException(SnmpConnectionException::class);
        $os->discoverTransceivers();
    }

    /** @param  array<string, string>  $voltages */
    #[TestWith([[]])]
    #[TestWith([[
        'ALCATEL-IND1-PORT-MIB::ddmPortSupplyVoltage.1001.1' => '0',
        'ALCATEL-IND1-PORT-MIB::ddmPortSupplyVoltage.1002.1' => '-200000',
    ]])]
    public function testNoPoweredTransceiversDoesNotLoadPortInventory(array $voltages): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('walk')->with('ALCATEL-IND1-PORT-MIB::ddmPortSupplyVoltage')
            ->andReturn(new SnmpResponse($voltages));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $os = Mockery::mock(OS\Aos7::class)->makePartial();
        $os->shouldNotReceive('getDevice');

        $this->assertCount(0, $os->discoverTransceivers());
    }
}
