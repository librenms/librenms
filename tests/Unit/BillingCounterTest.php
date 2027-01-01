<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use App\Facades\DeviceCache;
use App\Models\Device;
use LibreNMS\Billing;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Tests\TestCase;
use Mockery;

final class BillingCounterTest extends TestCase
{
    public function testCalculateDeltaBillsTheCounterDifference(): void
    {
        $this->assertSame(1500, Billing::calculateDelta(2500, 1000, 300, 1000000000));
        $this->assertSame(0, Billing::calculateDelta(1000, 1000, 300, 1000000000));
        // 37.5 GB in 300 seconds is exactly 1 Gbps
        $this->assertSame(37500000000, Billing::calculateDelta(37500000000, 0, 300, 1000000000));
    }

    public function testCalculateDeltaBillsNothingWhenTheCounterWentBackwards(): void
    {
        // a 64-bit counter that was reset
        $this->assertSame(0, Billing::calculateDelta(546575762, 949734348178, 300, 1000000000));
        $this->assertSame(0, Billing::calculateDelta(546575762, 949734348178, 300, 0));
        // a 32-bit counter that wrapped or was reset
        $this->assertSame(0, Billing::calculateDelta(120000000, 4170000000, 300, 100000000));
    }

    public function testCalculateDeltaBillsNothingAboveThePortSpeed(): void
    {
        // 25 Gbps on a 1 Gbps port
        $this->assertSame(0, Billing::calculateDelta(949734348178, 546575762, 300, 1000000000));
    }

    public function testCalculateDeltaIgnoresAnUnknownPortSpeed(): void
    {
        $this->assertSame(40000000000, Billing::calculateDelta(40000000000, 0, 300, 0));
        $this->assertSame(40000000000, Billing::calculateDelta(40000000000, 0, 300, null));
    }

    public function testGetValueUsesThe32BitCounterWhenThereIsNo64BitCounter(): void
    {
        $missing = new RawSnmpResponse("IF-MIB::ifHCInOctets.5 = No Such Object available on this agent at this OID\n");

        $this->assertSame(546575762, $this->getValue($missing, 1));
    }

    public function testGetValueDoesNotUseThe32BitCounterWhenThe64BitReadFailed(): void
    {
        $timeout = new RawSnmpResponse('', 'Timeout: No Response from udp:192.0.2.1:161', 1);
        $error = new RawSnmpResponse('', "Error in packet\nReason: (genError) A general failure occured", 2);

        $this->assertNull($this->getValue($timeout, 0));
        $this->assertNull($this->getValue($error, 0));
    }

    private function getValue(RawSnmpResponse $response, int $reads32Bit): ?int
    {
        $device = new Device(['hostname' => '192.0.2.1']);
        DeviceCache::shouldReceive('get', 'getPrimary')->andReturn($device);
        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('get')->withArgs(fn ($target, $oids): bool => $oids === ['IF-MIB::ifHCInOctets.5'])->once()->andReturn($response);
        $backend->shouldReceive('get')->withArgs(fn ($target, $oids): bool => $oids === ['IF-MIB::ifInOctets.5'])->times($reads32Bit)
            ->andReturn(new RawSnmpResponse("IF-MIB::ifInOctets.5 = 546575762\n"));
        $this->app->instance(SnmpBackendInterface::class, $backend);

        return Billing::getValue(1, 5, 'In');
    }
}
